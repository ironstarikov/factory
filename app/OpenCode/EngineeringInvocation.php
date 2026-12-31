<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * The boundary at which the Factory asks an engineering-ready runtime to do
 * some engineering.
 *
 * One operation: submit one prompt, to one native session, under one
 * authorised selection of primary agent, model and variant, against one server
 * that has been *verified* ready. It creates the session if there is not one
 * yet and continues it if there is, and then it stops — it does not wait,
 * follow, interrupt, detect completion, monitor descendants or account for
 * anything.
 *
 * ## What it requires before it sends anything
 *
 * **A verified readiness, not a started server.** The readiness milestone
 * measured `/api/info` answering 200 at 44 ms while the Factory's own provider
 * had not resolved until 4457 ms, so a prompt submitted on the strength of a
 * live endpoint is a prompt submitted to a runtime with no providers. Only
 * `ServerReadiness::READY` — the outcome of a completed verification, for this
 * workspace — permits a submission. Initialising, mismatched, timed out and
 * failed all refuse, and so does a readiness belonging to another workspace.
 *
 * **An authorised selection.** The model and the agent come from the
 * administrator's own document, through EngineeringSelection, which refuses
 * anything the runtime merely discovered in a provider's catalogue.
 *
 * **One invocation per workspace.** Enforced at three depths, which is not
 * belt-and-braces so much as three different failure modes: the server
 * lifecycle already refuses a second private server in a workspace that has
 * one, so a competing invocation cannot even get a runtime; the workspace's
 * own advisory lock is held across the whole submission, so two submissions
 * cannot interleave; and the runtime itself is asked whether any session is
 * already running, so a workspace whose previous prompt is still being worked
 * on refuses rather than stacking a second instruction on top of it.
 *
 * **A workspace nobody can describe.** A held workspace refuses before the
 * lock is taken and before anything reaches the wire. A hold is placed by an
 * interruption that could not establish that engineering execution had
 * stopped, which means an agent may still be editing the checkout; submitting
 * another instruction into that is stacking work onto work nobody can see.
 * Only an administrator releases one.
 *
 * ## What it refuses to do
 *
 * **It never retries.** Not on a timeout, not on a transport failure, not on a
 * 5xx. A retried POST against a session API is a duplicated instruction, and a
 * duplicated instruction is an engineering agent doing the work twice — with
 * real file changes, real tool calls and real money, none of which a retry can
 * take back. An attempt whose fate is unknown is reported as *uncertain* and
 * left alone.
 *
 * **It never reports acceptance as completion.** The prompt route returns the
 * user message. What happens afterwards is observed by machinery that does not
 * exist yet, and until it does, "the runtime has the instruction" is the
 * strongest claim available.
 *
 * **It is not a strategy and not a queue.** No Factory Request lifecycle status
 * is read or written here, nothing is dispatched, nothing is recorded durably
 * and no descendant is orchestrated. It is called with a prepared workspace, a
 * running server and a readiness, and it answers with an outcome.
 */
class EngineeringInvocation
{
    public function __construct(
        private readonly OpenCodeConfiguration $configuration,
        private readonly NativeSessions $sessions,
        private readonly ExecutionHolds $holds,
    ) {}

    /**
     * Authorise one selection against the administrator-owned configuration.
     *
     * Here rather than on the caller so that the authority is the same one the
     * installation, the configuration and readiness all read, and so that
     * nothing has to reach for the configuration itself to ask a question
     * about what is permitted.
     *
     * @throws OpenCodeException
     */
    public function authorise(string $agent, ?string $model = null, ?string $variant = null): EngineeringSelection
    {
        return EngineeringSelection::authorise($this->configuration->approved(), $agent, $model, $variant);
    }

    /**
     * Create a native session for this workspace, or retrieve an existing one.
     *
     * No prompt, no model call and no readiness requirement: creating a session
     * is a database write inside the runtime, costs nothing, and is how an
     * operator or a later milestone obtains an id to record. Retrieval
     * confirms the session is this workspace's.
     *
     * @param  array<string, string>  $metadata  Non-secret metadata recorded on a session being created.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function session(
        PreparedWorkspace $prepared,
        RunningServer $running,
        EngineeringSelection $selection,
        ?string $sessionId = null,
        array $metadata = [],
    ): NativeSession {
        $this->confirmWorkspace($prepared, $running);

        return $sessionId === null || trim($sessionId) === ''
            ? $this->sessions->create($prepared, $running, $selection, $metadata)
            : $this->sessions->get($prepared, $running, $sessionId);
    }

    /** Every message one session holds, as the runtime reports them.
     *
     * @return array<int, SessionMessage>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function messages(PreparedWorkspace $prepared, RunningServer $running, string $sessionId): array
    {
        $this->confirmWorkspace($prepared, $running);

        return $this->sessions->messages($prepared, $running, $sessionId);
    }

    /**
     * Establish, after the fact, what became of an uncertain submission.
     *
     * The one honest way out of "the request was made and no answer was
     * established", and it exists because the prompt was named before it was
     * sent: the session is read for *that exact identifier*, and finding it is
     * the runtime saying it has the instruction. Nothing is resubmitted to
     * find out — a retried POST against a session API is a duplicated
     * instruction, and a duplicated instruction is an engineering agent doing
     * the work twice.
     *
     * Three answers, and the third is the important one:
     *
     * - the message is there — the submission was accepted after all, and the
     *   identifier is the one the Factory minted;
     * - the message is not there **and** the session holds no message newer
     *   than the submission attempt — still uncertain. Absence from one page
     *   of the newest messages is not proof the runtime never recorded it;
     * - the session could not be read — still uncertain, for the same reason
     *   every unanswered question here is: not knowing is not an answer.
     *
     * A submission that is not uncertain is returned exactly as it is. There
     * is no path by which this turns an acceptance into a rejection.
     *
     * @throws OpenCodeException
     */
    public function resolve(
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
    ): PromptSubmission {
        $this->confirmWorkspace($prepared, $running);

        $requested = $submission->requestedMessageId;

        if (! $submission->uncertain() || $requested === null || $submission->sessionId === null) {
            return $submission;
        }

        try {
            $messages = $this->sessions->recent($prepared, $running, $submission->sessionId);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $submission->resolvedAs(
                PromptSubmission::UNCERTAIN,
                null,
                sprintf(
                    '%s The session was then read for message [%s] and could not be read either: %s. The boundary '
                        .'remains unresolved.',
                    (string) $submission->reason,
                    $requested,
                    $e->getMessage(),
                ),
                $submission->failure,
            );
        }

        foreach ($messages as $message) {
            if ($message->id === $requested) {
                return $submission->resolvedAs(
                    PromptSubmission::ACCEPTED,
                    $requested,
                    sprintf(
                        'the submission answered nothing, and the session was afterwards found to hold message [%s] '
                            .'— the identifier this invocation named before it submitted — so the runtime has the '
                            .'prompt. Nothing was resubmitted to establish that.',
                        $requested,
                    ),
                );
            }
        }

        return $submission->resolvedAs(
            PromptSubmission::UNCERTAIN,
            null,
            sprintf(
                '%s The session was then read and message [%s] was not among its newest %d; absence from one page is '
                    .'not evidence the runtime never recorded it, so the boundary remains unresolved and nothing was '
                    .'resubmitted.',
                (string) $submission->reason,
                $requested,
                count($messages),
            ),
            $submission->failure,
        );
    }

    /**
     * Submit one engineering prompt, and report what became of it.
     *
     * Every refusal that can be established without sending anything is
     * established first, in order, and each of them comes back as a rejection
     * with nothing on the wire. Once the prompt request is made, the only
     * outcomes are acceptance, the server's own refusal, and not knowing.
     *
     * A caller may name the message before it is sent. The pinned runtime
     * accepts the user message's own identifier on the prompt body, returns it
     * verbatim, treats a repeat of it within the same session as the original
     * message rather than a second one, and answers 409 for a repeat in
     * another session — all measured against a real server. Naming it is what
     * makes a durable identity possible *before* the submission, and what lets
     * an uncertain submission be resolved afterwards by reading the session
     * for that exact identifier. Omitted, the runtime mints one and the
     * behaviour is exactly what it always was.
     *
     * @param  string  $prompt  The engineering instruction, delivered over standard input into the container.
     * @param  string|null  $sessionId  An existing native session to continue, or null to create one.
     * @param  array<string, string>  $metadata  Non-secret metadata recorded on a session being created.
     * @param  string|null  $messageId  The native identifier to record this prompt under, minted before it is sent.
     *
     * @throws OpenCodeException A failure in authorisation, a held workspace, or the workspace itself; none of which is an outcome.
     * @throws WorkspaceException
     */
    public function submit(
        PreparedWorkspace $prepared,
        RunningServer $running,
        ServerReadiness $readiness,
        EngineeringSelection $selection,
        string $prompt,
        ?string $sessionId = null,
        array $metadata = [],
        ?string $messageId = null,
    ): PromptSubmission {
        $this->confirmWorkspace($prepared, $running);

        // Before the lock and before anything is sent: a workspace held
        // because nobody could say what was running in its container does not
        // get another instruction stacked on top of whatever that was.
        $this->holds->refuse($prepared);

        $startedAt = hrtime(true);

        return WorkspaceLock::hold(
            dirname($this->configuration->recordPath($prepared)),
            fn () => OpenCodeException::invocationBusy($prepared->workspaceId()),
            fn (): PromptSubmission => $this->attempt(
                $prepared, $running, $readiness, $selection, $prompt, $sessionId, $metadata, $messageId, $startedAt,
            ),
        );
    }

    /**
     * One attempt, under the workspace's lock.
     *
     * @param  array<string, string>  $metadata
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function attempt(
        PreparedWorkspace $prepared,
        RunningServer $running,
        ServerReadiness $readiness,
        EngineeringSelection $selection,
        string $prompt,
        ?string $sessionId,
        array $metadata,
        ?string $messageId,
        int $startedAt,
    ): PromptSubmission {
        // 1. The runtime must have been verified ready, for this workspace.
        $refusal = $this->readinessRefusal($prepared, $readiness);

        if ($refusal !== null) {
            return $this->rejected(
                $prepared, $selection, $sessionId, $refusal, 'runtime_not_engineering_ready', $startedAt,
                requestedMessageId: $messageId,
            );
        }

        // 2. The prompt must be a prompt, and the identifier it will be
        //    recorded under must be one the runtime will accept. Both are
        //    established before anything is sent.
        $refusal = $this->promptRefusal($prompt);

        if ($refusal !== null) {
            return $this->rejected(
                $prepared, $selection, $sessionId, $refusal, 'invalid_prompt', $startedAt,
                requestedMessageId: $messageId,
            );
        }

        if ($messageId !== null && ! SessionMessage::validIdentifier($messageId)) {
            return $this->rejected(
                $prepared, $selection, $sessionId,
                OpenCodeException::invalidMessageIdentifier($messageId)->getMessage(),
                'invalid_message_identifier', $startedAt, requestedMessageId: $messageId,
            );
        }

        // 3. The workspace must not already have engineering work running. A
        //    failure to establish that is itself a refusal: stacking a second
        //    instruction onto a session that may be mid-tool-call is worse
        //    than declining to submit.
        try {
            $active = $this->sessions->active($prepared, $running);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->rejected(
                $prepared, $selection, $sessionId,
                sprintf(
                    'whether this workspace already has engineering work running could not be established, and a '
                        .'second instruction is not submitted on an unestablished answer: %s',
                    $e->getMessage(),
                ),
                'session_activity_unknown', $startedAt, requestedMessageId: $messageId,
            );
        }

        if ($active !== []) {
            return $this->rejected(
                $prepared, $selection, $sessionId,
                sprintf(
                    'this workspace\'s runtime already reports %d running session(s) (%s), and only one engineering '
                        .'invocation per workspace is permitted',
                    count($active),
                    implode(', ', $active),
                ),
                'invocation_already_active', $startedAt, requestedMessageId: $messageId,
            );
        }

        // 4. The session: created now, or an existing one of this workspace's.
        try {
            $session = $this->session($prepared, $running, $selection, $sessionId, $metadata);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->rejected(
                $prepared, $selection, $sessionId,
                sprintf('no session was available to submit it to: %s', $e->getMessage()),
                $e->type,
                $startedAt,
                requestedMessageId: $messageId,
            );
        }

        $continued = $sessionId !== null && trim($sessionId) !== '';

        // 5. The selection, put on the session a continuation inherited.
        //    The pinned runtime's prompt body accepts no agent and no model,
        //    so the session is where a selection lives; a session created a
        //    moment ago already carries this one.
        if ($continued) {
            try {
                $this->sessions->select($prepared, $running, $session, $selection);
            } catch (OpenCodeException|WorkspaceException $e) {
                return $this->rejected(
                    $prepared, $selection, $session->id,
                    sprintf('the selection could not be put on the session: %s', $e->getMessage()),
                    $e->type, $startedAt, $continued, requestedMessageId: $messageId,
                );
            }
        }

        // 6. The prompt itself. Past this point "nothing happened" is no
        //    longer an available answer unless the server says so.
        try {
            $response = $this->sessions->prompt($prepared, $running, $session, $selection, $prompt, $messageId);
        } catch (OpenCodeException|WorkspaceException $e) {
            $type = $e->type;

            return in_array($type, self::NOTHING_WAS_SENT, true)
                ? $this->rejected(
                    $prepared, $selection, $session->id,
                    sprintf('the request was refused before it reached the server: %s', $e->getMessage()),
                    $type, $startedAt, $continued, requestedMessageId: $messageId,
                )
                : $this->uncertain(
                    $prepared, $selection, $session->id,
                    sprintf('the request was made and no answer was established: %s', $e->getMessage()),
                    $type, $startedAt, $continued, requestedMessageId: $messageId,
                );
        }

        if (! $response->successful) {
            return $this->rejected(
                $prepared, $selection, $session->id,
                sprintf('the runtime refused it with %s', $response->statusDescription()),
                'prompt_refused', $startedAt, $continued, sent: true, requestedMessageId: $messageId,
            );
        }

        $body = $response->json();

        if ($body === null) {
            // A 2xx whose body cannot be read is the hardest case there is:
            // the runtime most likely has the prompt, and nothing here is
            // entitled to assert that.
            return $this->uncertain(
                $prepared, $selection, $session->id,
                sprintf(
                    'the runtime answered the prompt route successfully with %d bytes that are not a JSON document, so '
                        .'acceptance was not established',
                    strlen($response->body),
                ),
                'prompt_answer_not_understood', $startedAt, $continued, requestedMessageId: $messageId,
            );
        }

        return new PromptSubmission(
            workspaceId: $prepared->workspaceId(),
            outcome: PromptSubmission::ACCEPTED,
            selection: $selection,
            sessionId: $session->id,
            continued: $continued,
            messageId: self::messageIdIn($body) ?? $messageId,
            requestedMessageId: $messageId,
            sent: true,
            elapsedMs: self::elapsedMs($startedAt),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Admission
    |--------------------------------------------------------------------------
    */

    /**
     * The transport failures that are established to have put nothing on the
     * wire.
     *
     * Each of them happens before the request: the first three are raised by
     * the transport's own argument and connection checks, and the fourth
     * during the version handshake the native client makes *before* every
     * call. Everything else that goes wrong during a submission is uncertain
     * by default, which is the direction that cannot cause a duplicate.
     */
    private const NOTHING_WAS_SENT = [
        'invalid_transport_request',
        'stale_connection',
        'connection_not_established',
        'transport_authentication_rejected',
    ];

    /** Why this readiness does not permit a submission, or null when it does. */
    private function readinessRefusal(PreparedWorkspace $prepared, ServerReadiness $readiness): ?string
    {
        if (! hash_equals($prepared->workspaceId(), $readiness->workspaceId)) {
            return sprintf(
                'the readiness verification offered belongs to workspace [%s] and this is workspace [%s]; readiness '
                    .'is established per server and is not transferable',
                $readiness->workspaceId,
                $prepared->workspaceId(),
            );
        }

        if (! $readiness->engineeringReady()) {
            return sprintf('the runtime is not engineering-ready (%s): %s', $readiness->state, (string) $readiness->refusal());
        }

        return null;
    }

    /**
     * Why this text is not a prompt, or null when it is.
     *
     * The ceiling is administrative and generous. It exists because the body
     * travels over standard input into a container and a prompt is not a
     * payload channel; a repository-sized instruction is a sign that something
     * other than an instruction is being submitted.
     */
    private function promptRefusal(string $prompt): ?string
    {
        if (trim($prompt) === '') {
            return 'the prompt is empty, and an empty instruction is not an engineering task';
        }

        if (! mb_check_encoding($prompt, 'UTF-8')) {
            return 'the prompt is not valid UTF-8, and the native API carries JSON';
        }

        $ceiling = max(1, (int) config('factory.opencode.invocation.max_prompt_bytes'));

        if (strlen($prompt) > $ceiling) {
            return sprintf(
                'the prompt is %d bytes and the configured ceiling is %d; an instruction that large is a payload and '
                    .'not a task',
                strlen($prompt),
                $ceiling,
            );
        }

        return null;
    }

    /**
     * Refuse a running server that is not this workspace's.
     *
     * The transport makes the decisive comparison on every single request —
     * the connection handle names the container, the port, the launch marker,
     * the process and its start ticks, and all of them are checked against the
     * workspace's own ownership record — so this is the cheap, early, legible
     * half of a check that is made properly either way.
     *
     * @throws OpenCodeException
     */
    private function confirmWorkspace(PreparedWorkspace $prepared, RunningServer $running): void
    {
        if (! hash_equals($prepared->workspaceId(), $running->workspaceId())) {
            throw OpenCodeException::staleConnection(sprintf(
                'the running server offered belongs to workspace [%s] and the prepared workspace is [%s]',
                $running->workspaceId(),
                $prepared->workspaceId(),
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Outcomes
    |--------------------------------------------------------------------------
    */

    private function rejected(
        PreparedWorkspace $prepared,
        EngineeringSelection $selection,
        ?string $sessionId,
        string $reason,
        ?string $failure,
        int $startedAt,
        bool $continued = false,
        bool $sent = false,
        ?string $requestedMessageId = null,
    ): PromptSubmission {
        return new PromptSubmission(
            workspaceId: $prepared->workspaceId(),
            outcome: PromptSubmission::REJECTED,
            selection: $selection,
            sessionId: $sessionId,
            continued: $continued,
            requestedMessageId: $requestedMessageId,
            reason: $reason,
            failure: $failure,
            sent: $sent,
            elapsedMs: self::elapsedMs($startedAt),
        );
    }

    private function uncertain(
        PreparedWorkspace $prepared,
        EngineeringSelection $selection,
        ?string $sessionId,
        string $reason,
        ?string $failure,
        int $startedAt,
        bool $continued = false,
        ?string $requestedMessageId = null,
    ): PromptSubmission {
        return new PromptSubmission(
            workspaceId: $prepared->workspaceId(),
            outcome: PromptSubmission::UNCERTAIN,
            selection: $selection,
            sessionId: $sessionId,
            continued: $continued,
            requestedMessageId: $requestedMessageId,
            reason: $reason,
            failure: $failure,
            sent: true,
            elapsedMs: self::elapsedMs($startedAt),
        );
    }

    /**
     * The identifier of the message the runtime recorded, when it reported one.
     *
     * Measured: the prompt route answers `{"data":{"id":"msg_…",
     * "type":"user","payload":{…}}}` — the **user** message, immediately, with
     * the assistant yet to produce a single token. That is exactly why
     * acceptance cannot be read as a result, and the id is carried because it
     * is the one durable handle this submission has inside the runtime.
     *
     * @param  array<mixed>  $body
     */
    private static function messageIdIn(array $body): ?string
    {
        $id = EffectiveConfiguration::payload($body)['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private static function elapsedMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
