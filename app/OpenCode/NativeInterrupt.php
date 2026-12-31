<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * The one native route that asks a session to stop.
 *
 * `POST /api/session/{id}/interrupt`, over the Factory's existing container
 * transport, against the workspace's own private server. One request, one
 * session, no waiting and no conclusion.
 *
 * ## What the route actually establishes, which is less than its name suggests
 *
 * It answers `{"interrupted":true}`. The feasibility study measured, against
 * the real pinned runtime, exactly what that `true` covers for the session it
 * was sent to and what it does not:
 *
 * | Interrupting the root stopped… | |
 * |---|---|
 * | its own model execution | **yes** |
 * | its in-flight provider call | **yes** — abandoned, and recorded no usage |
 * | its shell command and the process tree under it | **yes** — `sleep 600` and its `bash` parent were gone |
 * | its **descendant's** model execution | **no** — the child stayed `running` |
 * | the descendant's background job | **no** — still outstanding |
 *
 * So interruption **does not cascade**, and this class is therefore a single
 * request and emphatically not an operation: stopping an engineering
 * invocation means walking the tree, children first, rechecking it, and then
 * establishing from the activity routes whether anything is still running.
 * That is ExecutionInterruption's, and it is a separate class because an
 * accepted request and a stopped invocation are different claims.
 *
 * **An accepted request is never termination.** Even for the one session it
 * names: the answer means the runtime took the instruction, in the same way
 * the prompt route's answer means the runtime took the prompt. Nothing here
 * waits to see what became of it, and the response object says only what the
 * runtime said.
 *
 * And `true` is not the only thing it says. Measured against the real pinned
 * runtime while interrupting a four-session tree: the one session that was
 * actually executing answered `{"interrupted":true}`, and the three that were
 * not — the root, which had already handed off, and two descendants between
 * pieces of work — answered the route **successfully without saying they had
 * interrupted anything**. Both are recorded, separately, because "the runtime
 * took the request" and "the runtime says it stopped something" are different
 * facts, and neither of them is "the work has stopped".
 *
 * ## Nothing is approved and nothing is answered
 *
 * A session blocked on a permission request is interrupted like any other: the
 * request is left pending, the form is left unanswered, and the pending
 * interaction is preserved verbatim in the outcome. Granting a permission to
 * get a session moving so it can then be stopped would be the Factory
 * approving tool use on a human's behalf, which it does not do anywhere.
 */
class NativeInterrupt
{
    public function __construct(
        private readonly OpenCodeTransport $transport,
    ) {}

    /**
     * Ask one session to stop, and report what the runtime said.
     *
     * A refusal raises, because an interrupt that was not accepted is not a
     * session that was told to stop, and the caller has to be able to tell
     * "it took it" from "it would not take it" to decide whether to escalate
     * to terminating the process.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function interrupt(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $sessionId,
    ): SessionInterrupt {
        if (! NativeSession::validIdentifier($sessionId)) {
            throw OpenCodeException::invalidSessionIdentifier($sessionId);
        }

        $startedAt = hrtime(true);

        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'POST',
            '/api/session/'.$sessionId.'/interrupt',
            timeout: $this->requestTimeout(),
        );

        if (! $response->successful) {
            throw OpenCodeException::interruptionRefused($sessionId, $response->statusDescription());
        }

        $elapsed = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        // Measured as {"interrupted":true}. A 2xx with a body that does not
        // say so is reported as accepted-but-unconfirmed rather than refused:
        // the request was made, the runtime took it, and whether it uses that
        // exact field is a statement about its answer and not about the work.
        // Either way nothing here concludes the session stopped.
        $body = $response->json();
        $payload = $body === null ? null : EffectiveConfiguration::payload($body);

        return new SessionInterrupt(
            sessionId: $sessionId,
            accepted: true,
            acknowledged: is_array($payload) && ($payload['interrupted'] ?? null) === true,
            elapsedMs: $elapsed,
            note: $body === null
                ? sprintf(
                    'the runtime answered the interrupt route for [%s] successfully with %d bytes that are not a JSON '
                        .'document',
                    $sessionId,
                    strlen($response->body),
                )
                : null,
        );
    }

    private function requestTimeout(): int
    {
        return max(1, (int) config('factory.opencode.invocation.request_timeout'));
    }
}
