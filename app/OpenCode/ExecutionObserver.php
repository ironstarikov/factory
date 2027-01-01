<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Closure;

/**
 * One composite look at what a runtime is doing for one engineering
 * operation, scoped to one session tree.
 *
 * Four native reads and one derivation, and a fifth read only when the runtime
 * has touched a session those four do not explain: every session the runtime holds, every
 * outstanding background job, which sessions it reports running, what it is
 * waiting for a human to answer, and — from those — which descendants the
 * operation has turned out to have. It waits for nothing, decides nothing and
 * concludes nothing; what a look *means* is the caller's, and there are two
 * callers who mean entirely different things by it.
 *
 * **Completion detection** reads a look to ask whether the operation is over,
 * and needs a settling window of consecutive quiet ones before it may say so.
 * **Interruption** reads exactly the same look to ask whether work that has
 * been told to stop has stopped, and needs the same quiet for the opposite
 * reason. Both of them are wrong in the same way if they read a different
 * tree, a different job list or a different definition of running — so there
 * is one implementation of looking, and this is it.
 *
 * ## An empty list and an unanswered question are different facts
 *
 * Every read here must answer. A route that will not answer raises, and the
 * caller reports that it could not establish what the runtime was doing;
 * nothing defaults to an empty list, because the first means nothing is
 * running and the second means nobody knows, and the difference between them
 * is the difference between a finished invocation and a truncated one — or,
 * for interruption, between work that has stopped and work that is still
 * changing a repository.
 */
class ExecutionObserver
{
    public function __construct(
        private readonly NativeSessions $sessions,
        private readonly NativeActivity $activity,
        private readonly NativeHistory $history,
    ) {}

    /**
     * Look once, and report everything that look saw.
     *
     * @param  SessionTree  $tree  The sessions known to belong to the operation.
     * @param  int  $since  The runtime's own clock, as of the operation's anchor.
     * @param  int  $startedAt  The caller's `hrtime(true)` origin, for the observation's own stamp.
     * @param  (Closure(): void)|null  $between  Called between native reads, by a caller with something else to attend to.
     * @return array{observation: ExecutionObservation, tree: SessionTree, sessions: array<string, NativeSession>, jobs: array<int, NativeJob>}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function observe(
        PreparedWorkspace $prepared,
        RunningServer $running,
        SessionTree $tree,
        int $since,
        int $startedAt,
        ?Closure $between = null,
    ): array {
        $between ??= static fn () => null;
        $sessions = [];

        foreach ($this->activity->sessions($prepared, $running) as $session) {
            $sessions[$session->id] = $session;
        }

        $between();
        $jobs = $this->activity->jobs($prepared, $running);
        $between();
        $active = $this->sessions->active($prepared, $running);
        $between();
        $permissions = $this->activity->permissions($prepared, $running);
        $between();

        $before = $tree;
        $tree = $this->grow($prepared, $running, $tree, $sessions, $jobs, $active, $since, $between);
        $discovered = $tree->beyond($before);

        $outstanding = [];

        foreach ($jobs as $job) {
            if ($job->outstanding() && $tree->owns($job, $since)) {
                $outstanding[] = $job;
            }
        }

        $blockedOn = [];

        foreach ($permissions as $permission) {
            // A permission the runtime raised without naming a session is
            // still something waiting on a server that serves exactly one
            // engineering invocation, so it counts.
            if ($permission->sessionId === null || $tree->has($permission->sessionId)) {
                $blockedOn[] = $permission;
            }
        }

        $unobserved = [];

        foreach ($tree->ids as $sessionId) {
            $forms = $this->activity->forms($prepared, $running, $sessionId);
            $between();

            if ($forms === null) {
                $unobserved[] = $sessionId;

                continue;
            }

            foreach ($forms as $form) {
                $blockedOn[] = $form;
            }
        }

        return [
            'observation' => new ExecutionObservation(
                atMs: (int) round((hrtime(true) - $startedAt) / 1_000_000),
                sessionIds: $tree->ids,
                running: array_values(array_intersect($tree->ids, $active)),
                jobs: $outstanding,
                blockedOn: $blockedOn,
                discovered: $discovered,
                formsUnobserved: $unobserved,
            ),
            'tree' => $tree,
            'sessions' => $sessions,
            'jobs' => $jobs,
        ];
    }

    /**
     * Every session the operation now consists of.
     *
     * The lists say which sessions are new and which are busy. They do not say
     * that an old one is busy because this operation delegated to it again:
     * the delegating session's own records do, and those are read only when
     * something is left that they could explain. An operation with no anchor
     * takes in every descendant there is, and has nothing to ask.
     *
     * @param  array<string, NativeSession>  $sessions
     * @param  array<int, NativeJob>  $jobs
     * @param  array<int, string>  $active
     * @param  Closure(): void  $between
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function grow(
        PreparedWorkspace $prepared,
        RunningServer $running,
        SessionTree $tree,
        array $sessions,
        array $jobs,
        array $active,
        int $since,
        Closure $between,
    ): SessionTree {
        $root = $tree->ids[0];
        $tree = $tree->expand($sessions, $jobs, $since);
        $delegations = [];

        while ($since > 0
            && $tree->leavesUnexplained($sessions, $jobs, $active, $since)
            && ($unread = array_diff($tree->ids, array_keys($delegations))) !== []) {
            foreach ($unread as $sessionId) {
                $delegations[$sessionId] = $this->history->delegations(
                    $prepared, $running, $sessionId, $tree->from($sessionId) ?? $since, $sessionId === $root,
                    max(1, (int) config('factory.opencode.invocation.request_timeout')),
                );
                $between();
            }

            $tree = $tree->expand($sessions, $jobs, $since, $delegations);
        }

        return $tree;
    }
}
