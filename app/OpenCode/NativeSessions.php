<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * The four native session operations the Factory needs, and no more.
 *
 * Create one, retrieve one, read its messages, continue it. They are OpenCode's
 * own `POST /api/session`, `GET /api/session/{id}`,
 * `GET /api/session/{id}/message` and `POST /api/session/{id}/prompt`, called
 * over the Factory's existing container transport against the workspace's own
 * private server.
 *
 * ## There is no Factory session store, deliberately
 *
 * OpenCode persists sessions in SQLite under the per-workspace data directory
 * the Factory points `HOME` and the XDG variables at, and the feasibility
 * study demonstrated what that buys: four sessions, their costs and their
 * metadata all intact after the server process was replaced, and a
 * continuation that added two model calls without re-executing a single
 * historical tool operation. A Factory-side conversation store would duplicate
 * that, drift from it, and have to be migrated alongside it. The Factory keeps
 * the session **id** and asks the runtime for everything else.
 *
 * Continuation across a private server restart therefore needs nothing of its
 * own: a new server started in the same prepared workspace reads the same
 * database, and `POST /api/session/{id}/prompt` on the recorded id continues
 * the conversation. That is a property of where the data lives, not a feature
 * implemented here.
 *
 * ## Which workspace a session belongs to, and how much that can be proven
 *
 * Two checks, and they are not equally strong, so both are made and neither is
 * oversold.
 *
 * The **recorded one** is decisive where it applies: every session the Factory
 * creates carries the workspace id in its native `metadata`, and a session
 * whose recorded workspace is not this one is refused outright. Nothing else
 * writes that key.
 *
 * The **structural one** covers sessions the Factory did not create — a native
 * subagent's child session, for instance. It compares the directory the
 * runtime reports against the checkout location inside this container. That is
 * a genuinely weaker check and the study said why: every Factory container
 * mounts its checkout at the same path, so two workspaces produce the *same*
 * OpenCode project id. What actually isolates them is the separate data
 * directory — workspace 2 asking for workspace 1's session gets
 * `SessionNotFoundError`, which the study verified — and the directory
 * comparison is a consistency check on top of that, not the isolation itself.
 *
 * ## What it does not do
 *
 * It does not wait, poll, detect completion, follow descendants, interrupt
 * anything or retry anything. A prompt submission that cannot be established
 * to have been accepted is reported as uncertain and never sent again: the
 * study's own rule is that a retried POST against a session API is a
 * duplicated instruction, and a duplicated instruction is an engineering agent
 * doing the work twice.
 */
class NativeSessions
{
    /** The native metadata key the Factory records its workspace under. */
    public const WORKSPACE_KEY = 'factory_workspace_id';

    /** The native metadata key the Factory records its request under. */
    public const REQUEST_KEY = 'factory_request_id';

    public function __construct(
        private readonly OpenCodeTransport $transport,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Creating and retrieving
    |--------------------------------------------------------------------------
    */

    /**
     * Create one native session for an authorised selection.
     *
     * The agent and the model are sent on creation, so the session the runtime
     * persists is on the selection an operator made rather than on whatever
     * the configuration's defaults happen to be — the study confirmed `agent`
     * is stored per session and that model and agent may differ between
     * invocations.
     *
     * The metadata carries the workspace and, when there is one, the Factory
     * Request. It is the Factory's only writing on the runtime's own record,
     * it is non-secret by construction, and it is what makes a session's
     * ownership checkable later without a Factory-side table.
     *
     * @param  array<string, string>  $metadata  Additional non-secret metadata; the Factory's own keys win.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function create(
        PreparedWorkspace $prepared,
        RunningServer $running,
        EngineeringSelection $selection,
        array $metadata = [],
    ): NativeSession {
        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'POST',
            '/api/session',
            body: [
                'agent' => $selection->agent,
                'model' => $selection->nativeModel(),
                'metadata' => array_replace($metadata, [
                    self::WORKSPACE_KEY => $prepared->workspaceId(),
                ]),
            ],
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            throw OpenCodeException::sessionNotCreated($response->statusDescription());
        }

        $session = NativeSession::fromPayload($this->payload($response));

        // A session the Factory has just created in this workspace that comes
        // back belonging to another one is not a session anything may use.
        $this->confirmWorkspace($prepared, $session);

        return $session;
    }

    /**
     * Retrieve one existing session, confirming it belongs to this workspace.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function get(PreparedWorkspace $prepared, RunningServer $running, string $sessionId): NativeSession
    {
        $sessionId = $this->requireIdentifier($sessionId);

        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            '/api/session/'.$sessionId,
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            // A workspace asking for another workspace's session gets exactly
            // this, because the two runtimes have separate data directories.
            throw OpenCodeException::sessionNotFound($sessionId, $response->statusDescription());
        }

        $session = NativeSession::fromPayload($this->payload($response));

        if ($session->id !== $sessionId) {
            throw OpenCodeException::sessionNotUnderstood(sprintf(
                'session [%s] was requested and the runtime answered with session [%s]',
                $sessionId,
                $session->id,
            ));
        }

        $this->confirmWorkspace($prepared, $session);

        return $session;
    }

    /**
     * Every message in one session, oldest first, as the runtime reports them.
     *
     * One page of them: the configured ceiling, in ascending order. A session
     * longer than that is truncated rather than paged, deliberately — reading
     * a whole transcript is event collection's job and not this boundary's.
     *
     * @return array<int, SessionMessage>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function messages(PreparedWorkspace $prepared, RunningServer $running, string $sessionId): array
    {
        $sessionId = $this->requireIdentifier($sessionId);

        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            '/api/session/'.$sessionId.'/message',
            // The runtime answers newest-first by default — its own cursor
            // says "order":"desc" — and a conversation read backwards is a
            // conversation misread, so the order is asked for rather than
            // assumed. One page: pagination follows opaque cursors and
            // belongs with the instrumentation that needs whole transcripts.
            query: ['order' => 'asc', 'limit' => (string) $this->messageLimit()],
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            throw OpenCodeException::sessionNotFound($sessionId, $response->statusDescription());
        }

        $messages = [];

        foreach ($this->payload($response) as $entry) {
            $message = is_array($entry) ? SessionMessage::fromPayload($entry) : null;

            if ($message !== null) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * The newest messages of one session, newest first.
     *
     * The same route, asked the other way round, and it exists for exactly one
     * question: **did the prompt that was just submitted actually execute?**
     * Completion detection has to answer that against a session that may carry
     * an entire earlier conversation, and the ascending page above cannot — a
     * limit applied to an ascending order returns the *oldest* messages, which
     * are the ones that are certainly not this prompt's.
     *
     * A small page, deliberately: this is read while polling, every request is
     * a container execution, and the submitted user message and whatever
     * followed it are at the top.
     *
     * @return array<int, SessionMessage>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function recent(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $sessionId,
        ?int $limit = null,
    ): array {
        $sessionId = $this->requireIdentifier($sessionId);

        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            '/api/session/'.$sessionId.'/message',
            query: [
                'order' => 'desc',
                'limit' => (string) max(1, $limit ?? $this->recentLimit()),
            ],
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            throw OpenCodeException::sessionNotFound($sessionId, $response->statusDescription());
        }

        $messages = [];

        foreach ($this->payload($response) as $entry) {
            $message = is_array($entry) ? SessionMessage::fromPayload($entry) : null;

            if ($message !== null) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /*
    |--------------------------------------------------------------------------
    | Prompting
    |--------------------------------------------------------------------------
    */

    /**
     * Submit one prompt to one existing session.
     *
     * The agent and the model are **not** part of this request, because the
     * pinned runtime's prompt body does not accept them: they live on the
     * session, and select() is what puts this invocation's selection there.
     *
     * The body goes over the transport's standard input and is assembled
     * inside the container, so prompt text never appears in a host process
     * table. The response is the runtime's — by the study's measurement, the
     * **user message**, which means an answer here says the prompt was
     * accepted and says nothing whatever about any work being finished.
     *
     * This returns the transport's response rather than an interpretation of
     * it: deciding what "accepted", "rejected" and "uncertain" mean is the
     * invocation boundary's, which is where the distinction has to be made
     * once and made carefully.
     *
     * A caller may name the message itself. The pinned runtime accepts the
     * user message's own identifier on the prompt body's `id`, and three
     * properties of it were measured against a real server rather than read
     * out of a schema: the identifier comes back verbatim, submitting the same
     * identifier to the same session again returns the *original* message
     * rather than adding a second one, and submitting it to a different
     * session answers 409. A Factory that mints the identifier before it
     * submits therefore has a durable handle on the instruction that survives
     * a submission answering nothing at all — which is the whole point, and
     * the reason this parameter exists.
     *
     * @param  string|null  $messageId  The native identifier to record this prompt under, or null to let the runtime mint one.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function prompt(
        PreparedWorkspace $prepared,
        RunningServer $running,
        NativeSession $session,
        EngineeringSelection $selection,
        string $text,
        ?string $messageId = null,
    ): OpenCodeResponse {
        $body = [
            'text' => $text,
            // Stored on the message and never shown to the model, which
            // is exactly what it is for: an accepted prompt is findable
            // again afterwards by the workspace that submitted it.
            'metadata' => [self::WORKSPACE_KEY => $prepared->workspaceId()],
        ];

        if ($messageId !== null) {
            if (! SessionMessage::validIdentifier($messageId)) {
                throw OpenCodeException::invalidMessageIdentifier($messageId);
            }

            $body['id'] = $messageId;
        }

        return $this->transport->request(
            $prepared,
            $running->connection,
            'POST',
            '/api/session/'.$this->requireIdentifier($session->id).'/prompt',
            body: $body,
            timeout: $this->promptTimeout(),
        );
    }

    /**
     * Point an existing session at the selection this invocation authorised.
     *
     * Necessary because of a measured property of the pinned runtime: the
     * prompt route's body accepts `text` and attachments and **nothing else**
     * — `additionalProperties: false`, with no `agent` and no `model` — so the
     * agent and model a prompt runs on are the ones stored on the *session*.
     * A session created for this invocation already carries them; a session
     * being continued carries whatever the last invocation left on it, and
     * "explicitly selected" has to mean explicitly selected every time.
     *
     * Two requests, both answering 204, both idempotent, and both made before
     * the prompt rather than after it.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function select(
        PreparedWorkspace $prepared,
        RunningServer $running,
        NativeSession $session,
        EngineeringSelection $selection,
    ): void {
        $id = $this->requireIdentifier($session->id);

        foreach ([
            '/api/session/'.$id.'/agent' => ['agent' => $selection->agent],
            '/api/session/'.$id.'/model' => ['model' => $selection->nativeModel()],
        ] as $path => $body) {
            $response = $this->transport->request(
                $prepared,
                $running->connection,
                'POST',
                $path,
                body: $body,
                timeout: $this->requestTimeout(),
            );

            if (! $response->successful) {
                throw OpenCodeException::selectionNotApplied(
                    $selection->agent,
                    $selection->qualified(),
                    $response->statusDescription(),
                );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Activity
    |--------------------------------------------------------------------------
    */

    /**
     * The sessions the server says are running right now.
     *
     * Read for one purpose only — refusing a second concurrent engineering
     * invocation in a workspace that already has one — and emphatically **not**
     * a completion check. The study was unambiguous about why that distinction
     * matters: a root session reported success three times over 870 ms while
     * descendants were still working, and anything that treated an empty
     * active map as "finished" would have truncated the invocation and
     * under-reported its cost by about fifty times. Completion detection is
     * 5.1.4b's and composes several routes with a settling window; this reads
     * one route and only ever uses a *non-empty* answer, which is the
     * direction that cannot be wrong.
     *
     * @return array<int, string>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function active(PreparedWorkspace $prepared, RunningServer $running): array
    {
        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            '/api/session/active',
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            throw OpenCodeException::sessionActivityUnknown($response->statusDescription());
        }

        $payload = $this->payload($response);
        $sessions = [];

        foreach ($payload as $key => $value) {
            // Measured as a map of session id => activity; a list of ids and a
            // list of session objects are both read rather than refused.
            $id = is_string($key) ? $key : (is_array($value) ? ($value['sessionID'] ?? $value['id'] ?? null) : $value);

            if (is_string($id) && NativeSession::validIdentifier($id)) {
                $sessions[] = $id;
            }
        }

        return array_values(array_unique($sessions));
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership
    |--------------------------------------------------------------------------
    */

    /**
     * Refuse a session that is not this workspace's.
     *
     * @throws OpenCodeException
     */
    private function confirmWorkspace(PreparedWorkspace $prepared, NativeSession $session): void
    {
        $recorded = $session->recordedWorkspaceId();

        if ($recorded !== null && ! hash_equals($prepared->workspaceId(), $recorded)) {
            throw OpenCodeException::sessionNotInWorkspace($session->id, sprintf(
                'the Factory recorded it against workspace [%s] and this is workspace [%s]',
                $recorded,
                $prepared->workspaceId(),
            ));
        }

        if ($session->directory !== null && $session->directory !== $prepared->containerWorkspaceFolder) {
            throw OpenCodeException::sessionNotInWorkspace($session->id, sprintf(
                'the runtime reports it against directory [%s] and this workspace\'s checkout is at [%s] inside its '
                    .'own container',
                $session->directory,
                $prepared->containerWorkspaceFolder,
            ));
        }
    }

    /**
     * One caller-supplied session identifier, or a refusal.
     *
     * It becomes a URL path segment, so this is where traversal, query
     * injection and plain nonsense stop.
     *
     * @throws OpenCodeException
     */
    private function requireIdentifier(string $sessionId): string
    {
        $sessionId = trim($sessionId);

        if (! NativeSession::validIdentifier($sessionId)) {
            throw OpenCodeException::invalidSessionIdentifier($sessionId);
        }

        return $sessionId;
    }

    /**
     * The data out of one native answer, past its envelope.
     *
     * Every session route measured wraps its answer as
     * `{"location":{…},"data":…}`, and EffectiveConfiguration already knows
     * how to get past that; a bare answer is read as itself.
     *
     * @return array<mixed>
     *
     * @throws OpenCodeException
     */
    private function payload(OpenCodeResponse $response): array
    {
        $body = $response->json();

        if ($body === null) {
            throw OpenCodeException::sessionNotUnderstood(sprintf(
                'the runtime answered "%s %s" with %d bytes that are not a JSON document',
                $response->method,
                $response->path,
                strlen($response->body),
            ));
        }

        return EffectiveConfiguration::payload($body);
    }

    private function messageLimit(): int
    {
        return max(1, (int) config('factory.opencode.invocation.message_limit'));
    }

    private function recentLimit(): int
    {
        return max(1, (int) config('factory.opencode.completion.recent_messages'));
    }

    private function requestTimeout(): int
    {
        return max(1, (int) config('factory.opencode.invocation.request_timeout'));
    }

    private function promptTimeout(): int
    {
        return max(1, (int) config('factory.opencode.invocation.prompt_timeout'));
    }
}
