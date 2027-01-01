<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Closure;

/**
 * Whether an accepted engineering prompt has actually finished executing.
 *
 * The milestone this implements exists because of one measured trace. A root
 * session reported `session.execution.succeeded` at 10 561 ms with three
 * descendants still running, was woken by a background result, reported
 * success again at 10 999 ms, was woken again, and reported success a third
 * time at 11 431 ms. **Acting on the first would have truncated the
 * invocation, missed a file a subagent had not written yet, and under-reported
 * its cost by about fifty times.** Everything below is a consequence of that
 * 870-millisecond window.
 *
 * ## No single signal is completion, and each of them has been measured lying
 *
 * | Signal | What it actually establishes |
 * |---|---|
 * | `POST …/prompt` returned | The prompt was accepted. It answers with the *user message*. |
 * | A final assistant text | One turn produced text. |
 * | `session.execution.succeeded` | **This session's current run** ended. It fires repeatedly. |
 * | Root session inactivity | The root is idle *at one instant*; its descendants are not addressed. |
 * | `POST …/{id}/wait` | Per-session, experimental, and **returns while descendants run**. |
 * | `session.idle` | Never fired in any experiment. The type exists; nothing emits it. |
 *
 * So completion is **composed**, never read: the root plus every descendant
 * discovered recursively, `GET /api/session/active`, `GET
 * /api/experimental/job`, `GET /api/permission/request` and the per-session
 * form route, all quiet together, continuously, across a settling window that
 * comfortably exceeds the post-success activity the study measured.
 *
 * ## The algorithm, in the order it decides things
 *
 * 1. **Anchor the operation in the runtime's own clock.** The submitted user
 *    message is found by its native id and its creation time becomes `since`.
 *    Everything older than that belongs to an earlier prompt in a continued
 *    session and is not this operation's business — which is the whole of
 *    this milestone's continuation requirement, solved with the runtime's
 *    timestamps rather than with a Factory-side record.
 * 2. **Observe.** One composite look: discover descendants, intersect the
 *    active map with the tree, collect outstanding jobs, collect pending
 *    permissions and forms. A descendant is this operation's because its own
 *    work created it or delegated to it again, which is decided by the rules
 *    evidence is attributed by and not by when the session was created.
 * 3. **Waiting for a human is not working.** A pending permission or form ends
 *    the observation immediately as *blocked*. Nothing is approved and nothing
 *    is answered; the study measured a session with an unsatisfied permission
 *    reporting `running` indefinitely, so an observer that did not separate
 *    this would spend its entire ceiling and then report a timeout.
 * 4. **Quiet resets on any activity and on any new descendant.** The settling
 *    window restarts when something is running again, when a job appears, and
 *    when descendant discovery finds a session it had not seen — because a
 *    descendant discovered late is the one case where an observer could have
 *    been quiet about a tree that was never whole.
 * 5. **Completion needs evidence that *this* prompt executed.** Quiet alone is
 *    not enough: a session that was never woken is also quiet. Evidence is
 *    activity observed in the tree, a non-user message created after the
 *    anchor, or an outcome recorded on the root after it. Without evidence,
 *    quiet runs to the ceiling and reports *uncertain* rather than success.
 * 6. **Then, and only then, read outcomes.** Every session in the tree, its
 *    native `outcome` and its update time; every job seen during the
 *    operation. Failures are preserved with their identifiers.
 *
 * ## What it refuses to do
 *
 * It never approves a permission, never answers a form, never interrupts
 * anything, never terminates anything and never retries anything. It writes
 * nothing durably. And it never converts a failure to observe into a
 * conclusion: **a timeout or a transport failure does not establish that
 * engineering execution has stopped** — the study showed in-container work
 * surviving every host-side client — so those outcomes say what they saw and
 * leave `mayStillBeRunning()` true.
 *
 * Execution completion is also not achievement. That the runtime finished is
 * not that the objective was met; evaluating an objective belongs to a
 * strategy, and nothing here attempts it.
 */
class ExecutionCompletion
{
    public function __construct(
        private readonly NativeSessions $sessions,
        private readonly ExecutionObserver $observer,
    ) {}

    /**
     * Observe one accepted submission through to a terminal state.
     *
     * Bounded in every direction: each request carries the transport's own
     * deadline, the whole observation carries a configured ceiling, nothing
     * retries and nothing waits behind another process.
     *
     * @param  int|null  $ceilingMs  An observation ceiling imposed by the caller, in place of the configured one.
     * @param  (Closure(): void)|null  $between  Called between native reads. It must return promptly.
     *
     * @throws OpenCodeException A failure in the workspace or the handles themselves, which is not an outcome.
     */
    public function await(
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
        ?int $ceilingMs = null,
        ?Closure $between = null,
    ): ExecutionOutcome {
        $this->confirmWorkspace($prepared, $running, $submission);

        $startedAt = hrtime(true);
        $root = (string) $submission->sessionId;

        if (! $submission->accepted()) {
            // Nothing is observed on the strength of a submission that was not
            // established accepted. A rejection has nothing running behind it;
            // an uncertain submission has no anchor — the prompt may never
            // have arrived — and inventing one would mean reporting an
            // earlier prompt's quiet as this one's completion.
            return $this->outcome(
                $prepared, ExecutionOutcome::UNCERTAIN, $root, $submission, $startedAt,
                reason: sprintf(
                    'the prompt was not established accepted (%s), so there is no accepted execution to observe; %s',
                    $submission->outcome,
                    $submission->uncertain()
                        ? 'an uncertain submission is resolved by reading the session\'s own messages, not by waiting'
                        : 'nothing is running because of it',
                ),
                failure: 'prompt_not_accepted',
            );
        }

        $notes = [];

        try {
            $anchor = $this->anchor($prepared, $running, $root, $submission, $notes);
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->outcome(
                $prepared, ExecutionOutcome::UNCERTAIN, $root, $submission, $startedAt,
                reason: sprintf('the submitted prompt could not be located in its own session: %s', $e->getMessage()),
                failure: $e instanceof OpenCodeException ? $e->type : 'workspace_unavailable',
                notes: $notes,
            );
        }

        if ($anchor === null) {
            return $this->outcome(
                $prepared, ExecutionOutcome::UNCERTAIN, $root, $submission, $startedAt,
                reason: 'the session holds no message the submitted prompt could be anchored to, so historical '
                    .'activity could not be told apart from this prompt\'s',
                failure: 'prompt_not_in_session',
                notes: $notes,
            );
        }

        $ceiling = $ceilingMs ?? $this->timeoutMs();
        $settling = $this->settlingMs();
        $interval = $this->pollIntervalMs();

        $tree = SessionTree::rootedAt($root);
        /** @var array<int, ExecutionObservation> $observations */
        $observations = [];
        /** @var array<string, NativeJob> $seenJobs */
        $seenJobs = [];
        /** @var array<string, NativeSession> $rows */
        $rows = [];

        $executed = false;
        $quietSince = null;
        $quietObservations = 0;
        $unobservedForms = [];

        while (true) {
            try {
                $look = $this->observer->observe($prepared, $running, $tree, $anchor, $startedAt, $between);
            } catch (OpenCodeException|WorkspaceException $e) {
                // A failure to observe is never a conclusion about the work.
                return $this->outcome(
                    $prepared, ExecutionOutcome::UNCERTAIN, $root, $submission, $startedAt,
                    tree: $tree->ids, observations: $observations, executed: $executed, notes: $notes,
                    reason: sprintf('the runtime could not be observed: %s', $e->getMessage()),
                    failure: $e instanceof OpenCodeException ? $e->type : 'workspace_unavailable',
                    anchor: $anchor,
                );
            }

            $observation = $look['observation'];
            $observations[] = $observation;
            $tree = $look['tree'];
            $rows = $look['sessions'];

            foreach ($look['jobs'] as $job) {
                if ($tree->owns($job, $anchor)) {
                    $seenJobs[$job->id] = $job;
                }
            }

            foreach ($observation->formsUnobserved as $sessionId) {
                $unobservedForms[$sessionId] = true;
            }

            // Waiting for a human is its own outcome, and it is decided before
            // anything else: a blocked session reports "running" for ever.
            if ($observation->blocked()) {
                return $this->outcome(
                    $prepared, ExecutionOutcome::BLOCKED, $root, $submission, $startedAt,
                    tree: $tree->ids, observations: $observations, executed: true,
                    blockedOn: $observation->blockedOn,
                    running: $observation->running,
                    jobs: $observation->jobs,
                    notes: $this->notes($notes, $unobservedForms),
                    anchor: $anchor,
                );
            }

            if (! $observation->quiet()) {
                // Activity anywhere in the tree is evidence the prompt is
                // being executed, and it restarts the settling window.
                $executed = true;
                $quietSince = null;
                $quietObservations = 0;
            } else {
                if ($observation->expanded()) {
                    // A descendant discovered on this look means the tree was
                    // not whole on the previous ones, so their quiet was quiet
                    // about the wrong thing.
                    $quietSince = null;
                    $quietObservations = 0;
                }

                if (! $executed) {
                    $executed = $this->executionEvidence($prepared, $running, $root, $anchor, $rows, $notes);
                }

                $quietSince ??= hrtime(true);
                $quietObservations++;

                $settled = (int) round((hrtime(true) - $quietSince) / 1_000_000);

                // Two quiet observations at the least, whatever the clock
                // says: a settling window that one round trip can satisfy is
                // a window that measured the transport and not the runtime.
                if ($executed && $settled >= $settling && $quietObservations >= 2) {
                    return $this->terminal(
                        $prepared, $running, $root, $submission, $startedAt,
                        $tree->ids, $observations, $rows, $seenJobs, $anchor, $settled,
                        $this->notes($notes, $unobservedForms),
                    );
                }
            }

            if ($this->elapsedMs($startedAt) >= $ceiling) {
                return $executed
                    ? $this->outcome(
                        $prepared, ExecutionOutcome::TIMEOUT, $root, $submission, $startedAt,
                        tree: $tree->ids, observations: $observations, executed: true,
                        running: $observation->running, jobs: $observation->jobs,
                        reason: sprintf(
                            'the observation ceiling of %d ms passed with the session tree not yet quiet for the '
                                .'settling window of %d ms',
                            $ceiling, $settling,
                        ),
                        notes: $this->notes($notes, $unobservedForms),
                        anchor: $anchor,
                    )
                    : $this->outcome(
                        $prepared, ExecutionOutcome::UNCERTAIN, $root, $submission, $startedAt,
                        tree: $tree->ids, observations: $observations, executed: false,
                        reason: sprintf(
                            'nothing was ever observed executing the submitted prompt, and the tree being quiet is '
                                .'not evidence that it ran: the ceiling of %d ms passed without the runtime ever '
                                .'reporting activity, a message after the prompt, or an outcome on the session',
                            $ceiling,
                        ),
                        failure: 'execution_never_observed',
                        notes: $this->notes($notes, $unobservedForms),
                        anchor: $anchor,
                    );
            }

            usleep($interval * 1000);
        }
    }

    /**
     * Ask once, and report what is true now.
     *
     * The same composite observation without the waiting, for an operator or a
     * caller that wants to look. It **cannot** report completion and does not
     * try: a single quiet instant is exactly the thing the study measured
     * being wrong three times in 870 ms, and a settling window is the only
     * thing that distinguishes an invocation that has finished from one
     * between two pieces of work. Quiet comes back as `executing`, with the
     * reason saying so.
     *
     * It takes a session id rather than a submission, so it has **no anchor**
     * and therefore no way to tell a continued session's earlier descendants
     * from the current ones: the tree it reports is every descendant the
     * session has ever had. That is the right answer for "what is this session
     * doing" and the wrong one for "did my prompt finish", which is await()'s.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function look(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $rootSessionId,
    ): ExecutionOutcome {
        $startedAt = hrtime(true);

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

        $look = $this->observer->observe($prepared, $running, SessionTree::rootedAt($rootSessionId), 0, $startedAt);
        $observation = $look['observation'];

        if ($observation->blocked()) {
            return $this->lookOutcome(
                $prepared, ExecutionOutcome::BLOCKED, $rootSessionId, $observation, $startedAt,
            );
        }

        return $this->lookOutcome(
            $prepared, ExecutionOutcome::EXECUTING, $rootSessionId, $observation, $startedAt,
            reason: $observation->quiet()
                ? 'the tree is quiet at this instant, which is not completion: a root session was measured reporting '
                    .'success three times over 870 ms with descendants still working, so completion requires a '
                    .'settling window and this look deliberately did not wait for one'
                : $observation->summary(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Anchoring, evidence and outcomes
    |--------------------------------------------------------------------------
    */

    /**
     * When, on the runtime's own clock, this prompt entered the session.
     *
     * Found by the native identifier the prompt route returned, among the
     * newest messages of the root session. The runtime's clock is used rather
     * than the Factory's because every timestamp this is afterwards compared
     * against — session creation, session update, message creation — is the
     * runtime's too, and mixing two clocks to decide what is historical is how
     * a continued session's earlier work gets counted as this one's.
     *
     * **There is no fallback, and there must not be one.** An earlier version
     * of this anchored on the newest *user* message when the submitted one
     * could not be found, which quietly substituted "the latest instruction
     * this session received" for "the instruction this invocation submitted".
     * In a continued session those are different messages, and anchoring on
     * the wrong one attributes a previous prompt's descendants, activity and
     * quiet to this one — the precise confusion the anchor exists to prevent.
     * An unresolved boundary therefore stays unresolved: this returns null,
     * the operation is reported uncertain, and nothing is attributed to it.
     *
     * Two identifiers are looked for, in order, and both are the invocation's
     * own: the one the runtime reported, and the one the Factory asked the
     * runtime to record it under. The second matters where the first is
     * absent — a submission whose answer was never read still named its
     * message before it was sent.
     *
     * @param  array<int, string>  $notes
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function anchor(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $root,
        PromptSubmission $submission,
        array &$notes,
    ): ?int {
        $identifiers = array_values(array_unique(array_filter([
            $submission->messageId,
            $submission->requestedMessageId,
        ], fn (?string $id) => $id !== null && $id !== '')));

        if ($identifiers === []) {
            $notes[] = 'neither the runtime nor the Factory named the submitted message, so there is no identifier '
                .'this operation could be anchored on and no boundary was established';

            return null;
        }

        foreach ($this->sessions->recent($prepared, $running, $root) as $message) {
            if (in_array($message->id, $identifiers, true) && $message->createdAt !== null) {
                return $message->createdAt;
            }
        }

        $notes[] = sprintf(
            'the submitted message (%s) was not among the newest messages of session [%s], and an arbitrary newer '
                .'user message is not this invocation\'s identity: no boundary was established',
            implode(', ', $identifiers),
            $root,
        );

        return null;
    }

    /**
     * Whether anything establishes that the submitted prompt itself executed.
     *
     * Asked only when the tree is quiet and nothing has been observed running,
     * which is the one case where quiet could mean "finished" or could mean
     * "never started" — a continued session that the runtime never woke looks
     * exactly like a finished one from the activity routes alone.
     *
     * Three kinds of evidence, all from the runtime, all compared against the
     * anchor: a message after the prompt that is not another prompt, an
     * outcome recorded on the root since the prompt, or the root having been
     * updated since it in a way that carries an outcome. A failure to read any
     * of that is not evidence of anything and is reported as a note.
     *
     * @param  array<string, NativeSession>  $rows
     * @param  array<int, string>  $notes
     */
    private function executionEvidence(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $root,
        int $anchor,
        array $rows,
        array &$notes,
    ): bool {
        $session = $rows[$root] ?? null;

        if ($session !== null
            && $session->outcome !== null
            && ($session->updatedAt === null || $session->updatedAt >= $anchor)) {
            return true;
        }

        try {
            foreach ($this->sessions->recent($prepared, $running, $root) as $message) {
                if ($message->type !== 'user'
                    && $message->createdAt !== null
                    && $message->createdAt >= $anchor) {
                    return true;
                }
            }
        } catch (OpenCodeException|WorkspaceException $e) {
            $notes[] = sprintf(
                'whether the prompt produced any message could not be read on one poll, which establishes nothing '
                    .'either way: %s',
                $e->getMessage(),
            );
        }

        return false;
    }

    /**
     * The end of an observation that reached a quiescent tree.
     *
     * Outcomes are read **after** quiescence, not during it, because a session
     * mid-run carries the outcome of its previous run and reading one early is
     * reading the last invocation's answer. Each session of the tree is read
     * from the list the final observation already fetched, and a session the
     * list did not carry — discovered through a job, or past the list's
     * ceiling — is fetched by id rather than assumed to be fine.
     *
     * @param  array<int, string>  $tree
     * @param  array<int, ExecutionObservation>  $observations
     * @param  array<string, NativeSession>  $rows
     * @param  array<string, NativeJob>  $seenJobs
     * @param  array<int, string>  $notes
     */
    private function terminal(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $root,
        PromptSubmission $submission,
        int $startedAt,
        array $tree,
        array $observations,
        array $rows,
        array $seenJobs,
        int $anchor,
        int $settled,
        array $notes,
    ): ExecutionOutcome {
        $failures = [];

        foreach ($tree as $sessionId) {
            $session = $rows[$sessionId] ?? null;

            if ($session === null) {
                try {
                    $session = $this->sessions->get($prepared, $running, $sessionId);
                } catch (OpenCodeException|WorkspaceException $e) {
                    $notes[] = sprintf(
                        'session [%s] belongs to this operation and its outcome could not be read, so this completion '
                            .'does not account for it: %s',
                        $sessionId,
                        $e->getMessage(),
                    );

                    continue;
                }
            }

            if (! self::unsuccessful($session->outcome)) {
                continue;
            }

            // A continued session carries its previous run's outcome until the
            // new one ends, so an outcome older than this prompt is an earlier
            // prompt's and is not reported as this one's failure.
            if ($session->updatedAt !== null && $session->updatedAt < $anchor) {
                continue;
            }

            $failures[] = sprintf(
                'session %s (%s) ended with outcome "%s"',
                $sessionId,
                $sessionId === $root ? 'the root' : 'a descendant on agent '.($session->agent ?? 'not reported'),
                (string) $session->outcome,
            );
        }

        foreach ($seenJobs as $job) {
            if ($job->unsuccessful()) {
                $failures[] = sprintf(
                    'background job %s (%s) ended with status "%s"',
                    $job->id,
                    $job->kind ?? 'kind not reported',
                    (string) $job->status,
                );
            }
        }

        return $this->outcome(
            $prepared,
            $failures === [] ? ExecutionOutcome::COMPLETED : ExecutionOutcome::FAILED,
            $root, $submission, $startedAt,
            tree: $tree,
            observations: $observations,
            executed: true,
            failures: $failures,
            settledMs: $settled,
            notes: $notes,
            anchor: $anchor,
        );
    }

    /** Whether a native session outcome is one that did not succeed. */
    private static function unsuccessful(?string $outcome): bool
    {
        return $outcome !== null && in_array(strtolower($outcome), [
            'failed', 'failure', 'error', 'cancelled', 'canceled', 'aborted', 'interrupted',
        ], true);
    }

    /**
     * Refuse handles that are not this workspace's, or a submission that is
     * not this workspace's either.
     *
     * @throws OpenCodeException
     */
    private function confirmWorkspace(
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
    ): void {
        if (! hash_equals($prepared->workspaceId(), $running->workspaceId())) {
            throw OpenCodeException::staleConnection(sprintf(
                'the running server offered belongs to workspace [%s] and the prepared workspace is [%s]',
                $running->workspaceId(),
                $prepared->workspaceId(),
            ));
        }

        if (! hash_equals($prepared->workspaceId(), $submission->workspaceId)) {
            throw OpenCodeException::sessionNotInWorkspace((string) $submission->sessionId, sprintf(
                'the submission offered was made in workspace [%s] and this is workspace [%s]',
                $submission->workspaceId,
                $prepared->workspaceId(),
            ));
        }

        if ($submission->sessionId === null || ! NativeSession::validIdentifier($submission->sessionId)) {
            throw OpenCodeException::invalidSessionIdentifier((string) $submission->sessionId);
        }
    }

    /**
     * One outcome of an awaited observation.
     *
     * @param  array<int, string>  $tree
     * @param  array<int, ExecutionObservation>  $observations
     * @param  array<int, string>  $failures
     * @param  array<int, PendingInteraction>  $blockedOn
     * @param  array<int, string>  $running
     * @param  array<int, NativeJob>  $jobs
     * @param  array<int, string>  $notes
     */
    private function outcome(
        PreparedWorkspace $prepared,
        string $state,
        string $root,
        PromptSubmission $submission,
        int $startedAt,
        array $tree = [],
        array $observations = [],
        bool $executed = false,
        array $failures = [],
        array $blockedOn = [],
        array $running = [],
        array $jobs = [],
        int $settledMs = 0,
        ?string $reason = null,
        ?string $failure = null,
        array $notes = [],
        ?int $anchor = null,
    ): ExecutionOutcome {
        $tree = $tree === [] ? [$root] : $tree;

        return new ExecutionOutcome(
            workspaceId: $prepared->workspaceId(),
            state: $state,
            rootSessionId: $root,
            messageId: $submission->messageId ?? $submission->requestedMessageId,
            anchor: $anchor,
            sessionIds: $tree,
            descendants: array_values(array_filter($tree, fn (string $id) => $id !== $root)),
            failures: $failures,
            blockedOn: $blockedOn,
            running: $running,
            jobs: $jobs,
            observations: $observations,
            executed: $executed,
            settledMs: $settledMs,
            elapsedMs: $this->elapsedMs($startedAt),
            failure: $failure,
            reason: $reason,
            notes: $notes,
        );
    }

    /** One outcome of a look that deliberately did not wait. */
    private function lookOutcome(
        PreparedWorkspace $prepared,
        string $state,
        string $root,
        ExecutionObservation $observation,
        int $startedAt,
        ?string $reason = null,
    ): ExecutionOutcome {
        return new ExecutionOutcome(
            workspaceId: $prepared->workspaceId(),
            state: $state,
            rootSessionId: $root,
            sessionIds: $observation->sessionIds,
            descendants: array_values(array_filter($observation->sessionIds, fn (string $id) => $id !== $root)),
            blockedOn: $observation->blockedOn,
            running: $observation->running,
            jobs: $observation->jobs,
            observations: [$observation],
            elapsedMs: $this->elapsedMs($startedAt),
            reason: $reason,
            notes: $observation->formsUnobserved === [] ? [] : [self::formNote($observation->formsUnobserved)],
        );
    }

    /**
     * The notes an outcome carries about what could not be observed.
     *
     * @param  array<int, string>  $notes
     * @param  array<string, bool>  $unobservedForms
     * @return array<int, string>
     */
    private function notes(array $notes, array $unobservedForms): array
    {
        return $unobservedForms === []
            ? $notes
            : [...$notes, self::formNote(array_keys($unobservedForms))];
    }

    /** @param  array<int, string>  $sessions */
    private static function formNote(array $sessions): string
    {
        return sprintf(
            'this runtime did not implement the pending-forms route for %d session(s) (%s), so "waiting for a human" '
                .'was established from pending permission requests alone',
            count($sessions),
            implode(', ', $sessions),
        );
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }

    /**
     * The settling window, in milliseconds.
     *
     * The study's floor is 2 000 ms, which comfortably exceeds the ~900 ms of
     * post-"success" activity it measured. Configurable, and deliberately not
     * lower by default.
     */
    private function settlingMs(): int
    {
        return max(1, (int) config('factory.opencode.completion.settling'));
    }

    private function pollIntervalMs(): int
    {
        return max(1, (int) config('factory.opencode.completion.poll_interval'));
    }

    private function timeoutMs(): int
    {
        return max(1, (int) config('factory.opencode.completion.timeout')) * 1000;
    }
}
