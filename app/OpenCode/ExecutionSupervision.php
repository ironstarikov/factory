<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Closure;

/**
 * One engineering execution, given a deadline and stopped when it runs out.
 *
 * Two existing components, joined by one decision. ExecutionCompletion watches
 * an accepted prompt until the whole session tree comes to rest;
 * ExecutionInterruption stops a tree that will not. What this adds is the
 * **deadline on the work itself**, and the rule that reaching it is a reason
 * to stop the work rather than merely to stop watching it.
 *
 * ## The observation ceiling and the execution deadline are different things
 *
 * `completion.timeout` bounds *looking*. Reaching it produces an
 * `ExecutionOutcome::TIMEOUT`, which the study's own language is careful
 * about: the ceiling stops the observation and stops nothing else, and the
 * engineering work may still be running inside the container.
 *
 * `execution.deadline` bounds *the work*. Reaching it produces the same
 * timeout outcome — that part has not changed and must not, because what was
 * observed is what was observed — and then begins a bounded interruption of
 * the whole tree, which is what actually ends it. The two outcomes are
 * reported side by side and neither is allowed to overwrite the other.
 *
 * The runtime has no deadline of its own. The study stalled a provider
 * response for 120 seconds and the session stayed `running` with no native
 * timeout firing at all, so this ceiling is the Factory's or there is none.
 *
 * ## What is interrupted, and what is not
 *
 * - **timeout** — the deadline passed with work still running. Interrupted.
 * - **uncertain** — the runtime could not be observed, or nothing established
 *   that the prompt ran. Interrupted, because the one thing that is *not*
 *   established is that anything stopped.
 * - **blocked** — the runtime is waiting for a human. Interrupted by default,
 *   and configurably not. Nothing in the Factory answers a permission request
 *   or fills in a form — there is no approval channel in this milestone and
 *   adding one implicitly would be the Factory granting tool use on a human's
 *   behalf — so a blocked tree left alone waits for ever. Interrupting it
 *   preserves the pending request verbatim and stops the work; the
 *   configuration exists for an installation where a human is expected to
 *   answer it by hand instead.
 * - **completed** and **failed** — execution is over and the tree was observed
 *   at rest. Nothing to interrupt, and nothing is.
 *
 * ## What it never does
 *
 * It never retries, resumes or redispatches interrupted work. It never reports
 * interrupted work as a successful completion. It never removes a container or
 * discards a workspace. And it never answers anything the runtime is waiting
 * for a human to answer.
 */
class ExecutionSupervision
{
    public function __construct(
        private readonly ExecutionCompletion $completion,
        private readonly ExecutionInterruption $interruption,
    ) {}

    /**
     * Observe one accepted submission to its deadline, and stop it if the
     * deadline is what it reaches.
     *
     * @param  int|null  $deadlineMs  This execution's deadline, in place of the configured one.
     * @param  (Closure(): void)|null  $between  Called between native requests, throughout. It must return promptly
     *                                           and must not raise: it has no say in what supervision concludes.
     *
     * @throws OpenCodeException A failure in the workspace or the handles themselves, which is not an outcome.
     * @throws WorkspaceException
     */
    public function execute(
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
        ?int $deadlineMs = null,
        ?Closure $between = null,
    ): SupervisedExecution {
        $startedAt = hrtime(true);
        $deadline = $deadlineMs ?? $this->deadlineMs();

        $execution = $this->completion->await($prepared, $running, $submission, $deadline, $between);

        $because = $this->reasonToInterrupt($execution);

        if ($because === null) {
            return new SupervisedExecution(
                workspaceId: $prepared->workspaceId(),
                execution: $execution,
                deadlineMs: $deadline,
                elapsedMs: $this->elapsedMs($startedAt),
            );
        }

        $notes = [];
        $interruption = null;

        try {
            // The anchor goes with it. Interruption discovers the tree the
            // same way completion did, and handing it the operation's own
            // boundary is what stops a continued session's historical
            // descendants from being adopted into this invocation and
            // interrupted on its behalf. A run with no established boundary
            // passes none, and interruption then treats every descendant of
            // the root as in scope — which is the safe direction when the
            // question is "has anything stopped".
            $interruption = $this->interruption->stop(
                $prepared,
                $running,
                (string) $submission->sessionId,
                $execution->anchor,
                $between,
            );
        } catch (OpenCodeException|WorkspaceException $e) {
            // Interruption refuses handles that are not this workspace's, and
            // that is a programming error rather than an outcome. It is still
            // not allowed to destroy the execution outcome, which is the one
            // account of what the runtime actually did.
            $notes[] = sprintf(
                'engineering execution was not interrupted because the attempt could not be made at all: %s. Nothing '
                    .'establishes that the work has stopped.',
                $e->getMessage(),
            );
        }

        return new SupervisedExecution(
            workspaceId: $prepared->workspaceId(),
            execution: $execution,
            interruption: $interruption,
            deadlineMs: $deadline,
            elapsedMs: $this->elapsedMs($startedAt),
            interruptedBecause: $because,
            notes: $notes,
        );
    }

    /**
     * Why this execution has to be stopped, or null when it does not.
     *
     * The question is never "did it succeed" but "is anything still running",
     * which is why a *failed* execution is left alone and an *uncertain* one
     * is not: a failure was observed reaching rest, and an uncertainty is
     * precisely the absence of that observation.
     */
    private function reasonToInterrupt(ExecutionOutcome $execution): ?string
    {
        return match (true) {
            $execution->timedOut() => sprintf(
                'the execution deadline passed after %d ms with work still running, and reaching an observation '
                    .'ceiling stops nothing by itself',
                $execution->elapsedMs,
            ),
            $execution->blocked() => $this->interruptWhenBlocked()
                ? 'the runtime is waiting for a human and nothing here answers permissions or forms, so it would '
                    .'wait for ever'
                : null,
            $execution->uncertain() => sprintf(
                'execution state could not be established (%s), which does not establish that anything stopped',
                $execution->failure ?? 'no failure type recorded',
            ),
            default => null,
        };
    }

    private function deadlineMs(): int
    {
        return max(1, (int) config('factory.opencode.execution.deadline')) * 1000;
    }

    private function interruptWhenBlocked(): bool
    {
        return (bool) config('factory.opencode.execution.interrupt_when_blocked');
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
