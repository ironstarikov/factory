<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * The native routes that say what a runtime is still doing.
 *
 * Four reads, over the Factory's existing container transport, against the
 * workspace's own private server: every session the runtime holds, every
 * outstanding background job, every pending permission request, and the
 * pending forms of one session. Nothing here waits, decides, composes or
 * concludes — composing these into an answer about completion is
 * ExecutionCompletion's, and it is a separate class precisely because the
 * composition is the hard part and the reads are not.
 *
 * ## Why these four, and why none of them alone
 *
 * The feasibility study's §18 is the specification for this class, and its
 * conclusion was that the stable public API is **not sufficient**: the only
 * `wait` operation OpenCode offers is per-session, experimental, and returns
 * while the session's descendants are still running. Completion has to be
 * composed from `GET /api/session/active`, `GET /api/experimental/job` and
 * `GET /api/permission/request` — *all experimental* — plus the session list
 * for descendant discovery and the per-session form route for the one kind of
 * waiting a permission request does not cover.
 *
 * That makes this class the Factory's whole exposure to experimental surface
 * area for completion, which is why it is small, why every route is read by
 * name, and why an unreadable answer is a refusal rather than an empty list.
 * **An empty list and a failure to ask must never be the same value**: the
 * first means nothing is running and the second means nobody knows, and the
 * difference between them is the difference between a finished invocation and
 * a truncated one.
 *
 * ## `session.active` lives on NativeSessions and stays there
 *
 * The one activity route the Factory already had is not moved or duplicated.
 * NativeSessions::active() is read by the invocation boundary to refuse a
 * second concurrent prompt, and completion detection reads the same method for
 * the same answer. Two implementations of "which sessions are running" is one
 * more than there should be.
 */
class NativeActivity
{
    public function __construct(
        private readonly OpenCodeTransport $transport,
    ) {}

    /**
     * Every session the runtime holds, as it reports them.
     *
     * Descendant discovery's source: a native subagent's child session is
     * created by the runtime, at the parent's location, with `parentID` set,
     * and it appears here. The study verified the list includes children
     * created *after* an observer disconnected, which is exactly the case
     * descendant discovery exists for.
     *
     * One page, newest first as the runtime orders it, up to the configured
     * ceiling. A workspace whose runtime holds more sessions than that has
     * more history than one invocation's tree, and the tree is reconstructed
     * from what is here plus what the job route names.
     *
     * @return array<int, NativeSession>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function sessions(PreparedWorkspace $prepared, RunningServer $running): array
    {
        $payload = $this->read(
            $prepared, $running, '/api/session',
            ['limit' => (string) $this->sessionLimit()],
            fn (string $status) => OpenCodeException::sessionListUnknown($status),
        );

        $sessions = [];

        foreach ($payload as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            try {
                $sessions[] = NativeSession::fromPayload($entry);
            } catch (OpenCodeException) {
                // One unreadable row in a list is not a reason to refuse the
                // list: the tree is built from identifiers, and a row with no
                // usable identifier cannot be part of one.
                continue;
            }
        }

        return $sessions;
    }

    /**
     * Every background job the runtime is carrying.
     *
     * The route that makes subagent completion observable at all. A delegation
     * returns immediately with a session id and continues in a job, so a
     * parent that has stopped executing may still have three of these
     * outstanding — which is precisely the state the study's root session
     * reported success in, three times, while its descendants worked.
     *
     * @return array<int, NativeJob>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function jobs(PreparedWorkspace $prepared, RunningServer $running): array
    {
        $payload = $this->read(
            $prepared, $running, '/api/experimental/job', [],
            fn (string $status) => OpenCodeException::backgroundJobsUnknown($status),
        );

        $jobs = [];

        foreach ($payload as $entry) {
            $job = is_array($entry) ? NativeJob::fromPayload($entry) : null;

            if ($job !== null) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    /**
     * Every permission request waiting for an answer, across the server.
     *
     * Server-wide rather than per-session, which is the route the runtime
     * offers and is also the right scope: a descendant's permission request
     * blocks the invocation as surely as the root's, and a descendant the
     * tree has not discovered yet still appears here with its session named.
     *
     * @return array<int, PendingInteraction>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function permissions(PreparedWorkspace $prepared, RunningServer $running): array
    {
        $payload = $this->read(
            $prepared, $running, '/api/permission/request', [],
            fn (string $status) => OpenCodeException::pendingPermissionsUnknown($status),
        );

        return $this->interactions(PendingInteraction::PERMISSION, $payload);
    }

    /**
     * The forms one session is waiting to have answered, where the runtime
     * supports them.
     *
     * Per-session, because that is the only shape the route has, so this is
     * asked once for every session in the tree. Where the pinned runtime does
     * not implement it — a `404`, a `405` or a `501` — the answer is **null**
     * rather than an empty list, and completion detection records that as a
     * limitation of the observation instead of as evidence that nothing is
     * waiting. Any other unsuccessful answer is a failure, because a route
     * that exists and would not answer is not a route that said "none".
     *
     * @return array<int, PendingInteraction>|null
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function forms(PreparedWorkspace $prepared, RunningServer $running, string $sessionId): ?array
    {
        if (! NativeSession::validIdentifier($sessionId)) {
            throw OpenCodeException::invalidSessionIdentifier($sessionId);
        }

        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            '/api/session/'.$sessionId.'/form',
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            if (in_array($response->status, [404, 405, 501], true)) {
                return null;
            }

            throw OpenCodeException::pendingFormsUnknown($sessionId, $response->statusDescription());
        }

        return $this->interactions(PendingInteraction::FORM, $this->payload($response, fn (string $status) => OpenCodeException::pendingFormsUnknown($sessionId, $status)));
    }

    /*
    |--------------------------------------------------------------------------
    | Reading
    |--------------------------------------------------------------------------
    */

    /**
     * One list route, read or refused.
     *
     * @param  array<string, scalar>  $query
     * @param  callable(string): OpenCodeException  $refusal
     * @return array<mixed>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function read(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $path,
        array $query,
        callable $refusal,
    ): array {
        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            $path,
            query: $query,
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            throw $refusal($response->statusDescription());
        }

        return $this->payload($response, $refusal);
    }

    /**
     * The data out of one native answer, past its envelope.
     *
     * @param  callable(string): OpenCodeException  $refusal
     * @return array<mixed>
     *
     * @throws OpenCodeException
     */
    private function payload(OpenCodeResponse $response, callable $refusal): array
    {
        $body = $response->json();

        if ($body === null) {
            throw $refusal(sprintf(
                'a successful answer of %d bytes that is not a JSON document',
                strlen($response->body),
            ));
        }

        return EffectiveConfiguration::payload($body);
    }

    /**
     * One list of pending interactions, of one kind.
     *
     * @param  array<mixed>  $payload
     * @return array<int, PendingInteraction>
     */
    private function interactions(string $kind, array $payload): array
    {
        $pending = [];

        foreach ($payload as $entry) {
            $interaction = is_array($entry) ? PendingInteraction::fromPayload($kind, $entry) : null;

            if ($interaction !== null) {
                $pending[] = $interaction;
            }
        }

        return $pending;
    }

    private function requestTimeout(): int
    {
        return max(1, (int) config('factory.opencode.invocation.request_timeout'));
    }

    private function sessionLimit(): int
    {
        return max(1, (int) config('factory.opencode.completion.session_limit'));
    }
}
