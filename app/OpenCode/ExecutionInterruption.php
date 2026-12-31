<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Closure;

/**
 * Stopping engineering work that is running, and establishing that it stopped.
 *
 * ## Interruption does not cascade, which is the entire problem
 *
 * The feasibility study sent `POST /api/session/{id}/interrupt` to a root
 * session and measured what it did and did not reach. It stopped the root's
 * own model execution, abandoned its in-flight provider call, and killed its
 * shell command together with the whole process tree underneath it — the
 * `sleep 600` and its `bash` parent were both gone. It left the root's
 * **descendant** `running`, with its background job still outstanding, and
 * interrupting that child explicitly was what finally cleared `session.active`
 * and `experimental.job`.
 *
 * So stopping an invocation is a walk of the tree, not a request. And the tree
 * is not a fixed thing while the walk happens: a parent that has not been
 * interrupted yet may delegate again, and a child created after the round that
 * interrupted its parent has never been told to stop. Hence:
 *
 * 1. **Discover** the tree — root plus every descendant, recursively, through
 *    `parentID` and through the job route's parent/child pair.
 * 2. **Interrupt descendants before their parents**, deepest first, so a
 *    session is never told to stop while something above it is still able to
 *    create work beneath it.
 * 3. **Recheck.** Observe again, grow the tree again, and interrupt anything
 *    new — including jobs the runtime had not reported before.
 * 4. **Confirm from the activity routes**, never from the interrupt route's
 *    own answer, across a settling window of consecutive quiet observations.
 *
 * ## An accepted interruption is not termination
 *
 * `{"interrupted":true}` means the runtime took the request. The study
 * measured that exact answer for a session whose child went on working, so
 * nothing here concludes anything from it: confirmation comes from
 * `session.active`, `experimental.job` and `permission.request` all being
 * quiet for the whole tree, together, repeatedly.
 *
 * ## What it refuses to do
 *
 * **It approves nothing and answers nothing.** A session blocked on a
 * permission request reports itself `running` for ever, and is interrupted
 * like any other session; the pending request is preserved verbatim in the
 * outcome and left pending. Granting a permission so that a session can get
 * moving and then be stopped would be the Factory approving tool use on a
 * human's behalf.
 *
 * **It destroys no native state.** No session is deleted, no message is
 * removed, no outcome is rewritten, no data directory is touched and no
 * container is removed. The study established that telemetry survives
 * interruption but not container removal, and everything an operator needs to
 * find out what the invocation did is inside the runtime's own database.
 *
 * **It retries no engineering work.** Nothing is resumed, redispatched or
 * resubmitted. Interrupted work is reported as interrupted.
 *
 * ## When native interruption is not enough
 *
 * The escalation is the server lifecycle's existing, already-proven verified
 * termination: `SIGTERM` to the server's own PID **inside the container**,
 * confirmed there by reading `/proc` rather than inferred from the host,
 * escalating to `SIGKILL`, followed by a sweep for anything else carrying the
 * launch marker. That is deliberately not reimplemented here.
 *
 * And termination still does not establish containment. The study was explicit
 * that it never tested a `shell` call with `background: true` or a persistent
 * PTY against server termination, and that such processes may be re-parented
 * to PID 1 and survive. So a process table is read **before** interrupting and
 * again afterwards, and anything the container's init adopted in between is
 * reported as exactly what it is: an unaccounted-for process that outlived the
 * stopping. Where that happens, or where nothing could be established at all,
 * the workspace is **held** — refused for further engineering execution until
 * an administrator resolves it — and the container, the checkout and the
 * native session state are left exactly as they are, because they are the
 * evidence.
 */
class ExecutionInterruption
{
    public function __construct(
        private readonly ExecutionObserver $observer,
        private readonly NativeInterrupt $interrupt,
        private readonly OpenCodeServer $server,
        private readonly ContainerProcesses $processes,
        private readonly ExecutionHolds $holds,
    ) {}

    /**
     * Stop one engineering operation's session tree, and report what that
     * established.
     *
     * Bounded in every direction: each request carries the transport's own
     * deadline, the whole interruption carries its own, cleanup carries a
     * separate one, the number of rounds is capped, and nothing waits behind
     * another process.
     *
     * @param  string  $rootSessionId  The session the prompt was submitted to.
     * @param  int|null  $since  The runtime's clock as of the operation's anchor, scoping the tree to this operation.
     * @param  (Closure(): void)|null  $between  Called between native requests. It must return promptly.
     *
     * @throws OpenCodeException Handles that are not this workspace's, which is not an outcome.
     */
    public function stop(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $rootSessionId,
        ?int $since = null,
        ?Closure $between = null,
    ): InterruptionOutcome {
        if (! hash_equals($prepared->workspaceId(), $running->workspaceId())) {
            throw OpenCodeException::staleConnection(sprintf(
                'the running server offered belongs to workspace [%s] and the prepared workspace is [%s]',
                $running->workspaceId(),
                $prepared->workspaceId(),
            ));
        }

        if (! NativeSession::validIdentifier($rootSessionId)) {
            throw OpenCodeException::invalidSessionIdentifier($rootSessionId);
        }

        $startedAt = hrtime(true);
        $notes = [];

        // Taken before anything is asked to stop, so that a process adopted by
        // init afterwards can be told from one that was always there.
        $baseline = $this->residue($prepared, $notes, 'before interrupting anything');

        $state = new InterruptionState(SessionTree::rootedAt($rootSessionId));

        $deadline = $this->deadlineMs();
        $settling = $this->settlingMs();
        $interval = $this->pollIntervalMs();
        $maxRounds = $this->rounds();

        while (true) {
            try {
                $look = $this->observer->observe($prepared, $running, $state->tree, $since ?? 0, $startedAt, $between);
            } catch (OpenCodeException|WorkspaceException $e) {
                // A failure to observe is never a conclusion about the work —
                // in this direction least of all, because the thing that would
                // be concluded is "it stopped".
                return $this->escalate(
                    $prepared, $running, $state, $startedAt, $baseline, $notes,
                    sprintf('the runtime could not be observed while interrupting it: %s', $e->getMessage()),
                    $e instanceof OpenCodeException ? $e->type : 'workspace_unavailable',
                );
            }

            $observation = $look['observation'];
            $state->record($observation, $look['tree']);

            if ($observation->quiet() && ! $observation->blocked()) {
                $settled = $state->quiet($settling);

                if ($settled !== null) {
                    return $this->stoppedOutcome($prepared, $state, $startedAt, $baseline, $notes, $settled);
                }
            } else {
                $state->working();

                if ($state->rounds >= $maxRounds) {
                    return $this->escalate(
                        $prepared, $running, $state, $startedAt, $baseline, $notes,
                        sprintf(
                            'the whole session tree was interrupted %d times and the runtime still reports work for '
                                .'it (%s), so native interruption is not stopping it',
                            $state->rounds,
                            $observation->summary(),
                        ),
                        'interruption_ineffective',
                    );
                }

                $refusal = $this->interruptTree($prepared, $running, $state, $between);

                if ($refusal !== null) {
                    return $this->escalate(
                        $prepared, $running, $state, $startedAt, $baseline, $notes, $refusal['because'], $refusal['failure'],
                    );
                }
            }

            if ($this->elapsedMs($startedAt) >= $deadline) {
                return $this->escalate(
                    $prepared, $running, $state, $startedAt, $baseline, $notes,
                    sprintf(
                        'the interruption deadline of %d ms passed with the runtime still reporting work for the tree '
                            .'(%s)',
                        $deadline,
                        $observation->summary(),
                    ),
                    'interruption_deadline',
                );
            }

            usleep($interval * 1000);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Interrupting
    |--------------------------------------------------------------------------
    */

    /**
     * One round: ask every session of the tree to stop, deepest first.
     *
     * Every session, not only the ones reported running. A session the active
     * map does not name may still be carrying an outstanding job, may be
     * blocked on a permission and therefore reporting itself running
     * indefinitely, or may be about to be woken by a background result — the
     * study measured a root woken three times after it had reported success.
     * One idle session costs one local POST; one missed session costs the
     * invocation.
     *
     * A round that could not put a single request on the wire is a round that
     * established nothing, and escalates rather than being repeated: if the
     * transport is gone, interrupting is not what is going to stop this.
     *
     * @return array{because: string, failure: string}|null
     */
    private function interruptTree(
        PreparedWorkspace $prepared,
        RunningServer $running,
        InterruptionState $state,
        ?Closure $between,
    ): ?array {
        $state->rounds++;
        $accepted = 0;
        $refusals = [];

        foreach ($state->tree->deepestFirst() as $sessionId) {
            $depth = $state->tree->depth($sessionId);

            try {
                $state->interrupts[] = $this->interrupt
                    ->interrupt($prepared, $running, $sessionId)
                    ->atDepth($depth);

                $accepted++;
            } catch (OpenCodeException|WorkspaceException $e) {
                $failure = $e instanceof OpenCodeException ? $e->type : 'workspace_unavailable';

                $state->interrupts[] = SessionInterrupt::refused($sessionId, $e->getMessage(), $failure, $depth);
                $refusals[] = $failure;
            }

            if ($between !== null) {
                $between();
            }
        }

        if ($accepted > 0 || $refusals === []) {
            return null;
        }

        return [
            'because' => sprintf(
                'not one of the %d session(s) in the tree could be asked to stop (%s), so nothing has been '
                    .'interrupted at all',
                count($refusals),
                implode(', ', array_unique($refusals)),
            ),
            'failure' => $refusals[0],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Escalating
    |--------------------------------------------------------------------------
    */

    /**
     * Native interruption did not establish that execution stopped, so the
     * server process is terminated and its death verified inside the
     * container.
     *
     * The capability is the server lifecycle's and is used unchanged: identity
     * re-checked immediately before the signal, `SIGTERM` then `SIGKILL`,
     * confirmation from `/proc` inside the container rather than from the
     * host, and a sweep for anything else carrying the launch marker. The
     * ownership record is removed only after termination is established, so a
     * failure here leaves the workspace refusing the next start, which is the
     * correct state for a workspace nobody can describe.
     *
     * Cleanup has its own deadline. It is deliberately not the interruption's
     * remaining budget: an interruption that burned its whole deadline is
     * exactly the case where terminating the process matters most.
     *
     * @param  array{state: string, because: string, orphans: array<int, array{pid: int, runtime: bool}>}  $baseline
     * @param  array<int, string>  $notes
     */
    private function escalate(
        PreparedWorkspace $prepared,
        RunningServer $running,
        InterruptionState $state,
        int $startedAt,
        array $baseline,
        array $notes,
        string $reason,
        string $failure,
    ): InterruptionOutcome {
        $cleanupStartedAt = hrtime(true);
        $cleanupDeadline = $this->cleanupDeadlineMs();

        try {
            $shutdown = $this->server->stop($prepared, $running->connection);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->uncertainOutcome(
                $prepared, $state, $startedAt, $baseline, $notes,
                sprintf(
                    '%s; the server process could not then be confirmed terminated either: %s',
                    rtrim($reason, '. '),
                    $e->getMessage(),
                ),
                $e instanceof OpenCodeException ? $e->type : 'workspace_unavailable',
            );
        }

        $cleanupMs = (int) round((hrtime(true) - $cleanupStartedAt) / 1_000_000);

        if ($cleanupMs > $cleanupDeadline) {
            $notes[] = sprintf(
                'cleanup took %d ms against its own deadline of %d ms; termination was still established inside the '
                    .'container, which is what the deadline exists to bound rather than to invalidate',
                $cleanupMs,
                $cleanupDeadline,
            );
        }

        $residue = $this->compareResidue($prepared, $baseline, $notes, 'after terminating the server');

        // After an escalation, an unreadable process table is itself an
        // uncertainty about the container: the server is confirmed gone and
        // what it may have left behind is unknown.
        $contained = $residue['state'] === 'read' && $residue['pids'] === [];

        return $this->outcome(
            $prepared, InterruptionOutcome::TERMINATED, $state, $startedAt, $notes,
            shutdown: $shutdown,
            residue: $residue,
            reason: $reason,
            failure: $failure,
            hold: $contained ? null : $this->placeHold(
                $prepared, $state, InterruptionOutcome::TERMINATED, $residue,
                $residue['state'] !== 'read'
                    ? sprintf(
                        'the server was confirmed terminated and the container could not then be read for processes '
                            .'it may have left behind: %s',
                        $residue['because'],
                    )
                    : sprintf(
                        'the server was confirmed terminated and process(es) %s in the container outlived it',
                        implode(', ', $residue['pids']),
                    ),
                $notes,
            ),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Outcomes
    |--------------------------------------------------------------------------
    */

    /**
     * The end of an interruption that observed the tree come to rest.
     *
     * @param  array{state: string, because: string, orphans: array<int, array{pid: int, runtime: bool}>}  $baseline
     * @param  array<int, string>  $notes
     */
    private function stoppedOutcome(
        PreparedWorkspace $prepared,
        InterruptionState $state,
        int $startedAt,
        array $baseline,
        array $notes,
        int $settled,
    ): InterruptionOutcome {
        $residue = $this->compareResidue($prepared, $baseline, $notes, 'after interrupting the tree');

        // Here, unlike after an escalation, an unreadable process table is a
        // note and not an uncertainty: execution was positively observed to
        // have stopped, which is the stronger evidence, and the server is
        // still running and still answerable.
        $reached = $state->rounds === 0 ? InterruptionOutcome::QUIET : InterruptionOutcome::INTERRUPTED;

        return $this->outcome(
            $prepared, $reached, $state, $startedAt, $notes,
            residue: $residue,
            settledMs: $settled,
            hold: $residue['pids'] === [] ? null : $this->placeHold(
                $prepared, $state, $reached, $residue,
                sprintf(
                    'engineering execution was confirmed stopped and process(es) %s in the container were adopted by '
                        .'init while it was being stopped',
                    implode(', ', $residue['pids']),
                ),
                $notes,
            ),
        );
    }

    /**
     * The end of an interruption that established nothing.
     *
     * @param  array{state: string, because: string, orphans: array<int, array{pid: int, runtime: bool}>}  $baseline
     * @param  array<int, string>  $notes
     */
    private function uncertainOutcome(
        PreparedWorkspace $prepared,
        InterruptionState $state,
        int $startedAt,
        array $baseline,
        array $notes,
        string $reason,
        string $failure,
    ): InterruptionOutcome {
        $residue = $this->compareResidue($prepared, $baseline, $notes, 'after failing to stop the tree');

        return $this->outcome(
            $prepared, InterruptionOutcome::UNCERTAIN, $state, $startedAt, $notes,
            residue: $residue,
            reason: $reason,
            failure: $failure,
            hold: $this->placeHold($prepared, $state, InterruptionOutcome::UNCERTAIN, $residue, $reason, $notes),
        );
    }

    /**
     * One interruption outcome, assembled.
     *
     * @param  array<int, string>  $notes
     * @param  array{state: string, because: string, pids: array<int, int>, runtime: bool}|null  $residue
     */
    private function outcome(
        PreparedWorkspace $prepared,
        string $state,
        InterruptionState $progress,
        int $startedAt,
        array $notes,
        ?ServerShutdown $shutdown = null,
        ?array $residue = null,
        int $settledMs = 0,
        ?string $reason = null,
        ?string $failure = null,
        ?ExecutionHold $hold = null,
    ): InterruptionOutcome {
        $last = $progress->last();

        return new InterruptionOutcome(
            workspaceId: $prepared->workspaceId(),
            state: $state,
            rootSessionId: $progress->root(),
            sessionIds: $progress->tree->ids,
            discovered: $progress->discovered,
            interrupts: $progress->interrupts,
            observations: $progress->observations,
            blockedOn: $last?->blockedOn ?? [],
            running: $last?->running ?? [],
            jobs: $last?->jobs ?? [],
            shutdown: $shutdown,
            residual: $residue['pids'] ?? [],
            residualRuntime: $residue['runtime'] ?? false,
            rounds: $progress->rounds,
            settledMs: $settledMs,
            elapsedMs: $this->elapsedMs($startedAt),
            failure: $failure,
            reason: $reason,
            notes: $progress->formNotes($notes),
            hold: $hold,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Containment
    |--------------------------------------------------------------------------
    */

    /**
     * Hold this workspace against further engineering execution.
     *
     * A hold that cannot be written is a serious thing and says so, but it
     * does not replace the outcome that caused it: the interruption's own
     * report is what an operator needs, and losing it to a filesystem failure
     * would be losing the only account of what happened.
     *
     * @param  array{state: string, because: string, pids: array<int, int>, runtime: bool}  $residue
     * @param  array<int, string>  $notes
     */
    private function placeHold(
        PreparedWorkspace $prepared,
        InterruptionState $state,
        string $interruptionState,
        array $residue,
        string $reason,
        array &$notes,
    ): ?ExecutionHold {
        $hold = new ExecutionHold(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            reason: $reason,
            state: $interruptionState,
            rootSessionId: $state->root(),
            sessionIds: $state->tree->ids,
            residualPids: $residue['pids'],
            notes: $notes,
            placedAt: time(),
        );

        try {
            return $this->holds->place($prepared, $hold);
        } catch (OpenCodeException $e) {
            $notes[] = sprintf(
                'this workspace should be held against further engineering execution and the hold could not be '
                    .'recorded, so nothing will refuse the next invocation: %s',
                $e->getMessage(),
            );

            return null;
        }
    }

    /**
     * Read the container's process table, tolerantly.
     *
     * @param  array<int, string>  $notes
     * @return array{state: string, because: string, orphans: array<int, array{pid: int, runtime: bool}>}
     */
    private function residue(PreparedWorkspace $prepared, array &$notes, string $when): array
    {
        try {
            $residue = $this->processes->residue(
                $prepared,
                (string) config('factory.opencode.install_path'),
                $this->cleanupDeadlineSeconds(),
            );
        } catch (WorkspaceException $e) {
            $residue = ['state' => 'unknown', 'because' => $e->getMessage(), 'orphans' => []];
        }

        if ($residue['state'] !== 'read') {
            $notes[] = sprintf(
                'the container\'s process table could not be read %s, so whether anything the runtime started '
                    .'outlived it is not established: %s',
                $when,
                $residue['because'],
            );
        }

        return $residue;
    }

    /**
     * What the container's init adopted while the Factory was stopping things.
     *
     * The comparison is by process id against a list taken before anything was
     * interrupted. A process that was already adopted is somebody else's — a
     * container legitimately runs the development user's own daemons — and a
     * process adopted since had a parent that has gone, which during an
     * interruption is the signature of a tool process outliving the session or
     * the server that started it.
     *
     * With no baseline there is no comparison, and this says so rather than
     * reporting every adopted process as a survivor.
     *
     * @param  array{state: string, because: string, orphans: array<int, array{pid: int, runtime: bool}>}  $baseline
     * @param  array<int, string>  $notes
     * @return array{state: string, because: string, pids: array<int, int>, runtime: bool}
     */
    private function compareResidue(PreparedWorkspace $prepared, array $baseline, array &$notes, string $when): array
    {
        $after = $this->residue($prepared, $notes, $when);

        if ($after['state'] !== 'read') {
            return ['state' => $after['state'], 'because' => $after['because'], 'pids' => [], 'runtime' => false];
        }

        if ($baseline['state'] !== 'read') {
            $notes[] = sprintf(
                'the container holds %d process(es) of the development user\'s that init has adopted, and with no '
                    .'readable process table from before the interruption none of them can be attributed to it '
                    .'either way',
                count($after['orphans']),
            );

            return ['state' => 'unknown', 'because' => 'there was no baseline to compare against', 'pids' => [], 'runtime' => false];
        }

        $before = array_column($baseline['orphans'], 'pid');
        $new = array_values(array_filter($after['orphans'], fn (array $o) => ! in_array($o['pid'], $before, true)));

        return [
            'state' => 'read',
            'because' => $new === []
                ? 'no process of the development user\'s was adopted by init while this was happening'
                : sprintf(
                    'process(es) %s were adopted by init while this was happening',
                    implode(', ', array_column($new, 'pid')),
                ),
            'pids' => array_column($new, 'pid'),
            'runtime' => array_sum(array_column($new, 'runtime')) > 0,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Settings
    |--------------------------------------------------------------------------
    */

    private function elapsedMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }

    private function deadlineMs(): int
    {
        return max(1, (int) config('factory.opencode.execution.interruption.deadline')) * 1000;
    }

    private function settlingMs(): int
    {
        return max(1, (int) config('factory.opencode.execution.interruption.settling'));
    }

    private function pollIntervalMs(): int
    {
        return max(1, (int) config('factory.opencode.execution.interruption.poll_interval'));
    }

    private function rounds(): int
    {
        return max(1, (int) config('factory.opencode.execution.interruption.rounds'));
    }

    private function cleanupDeadlineSeconds(): int
    {
        return max(1, (int) config('factory.opencode.execution.interruption.cleanup_deadline'));
    }

    private function cleanupDeadlineMs(): int
    {
        return $this->cleanupDeadlineSeconds() * 1000;
    }
}
