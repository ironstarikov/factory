<?php

namespace App\OpenCode;

/**
 * The sessions one engineering operation turned out to consist of, and how
 * they are related.
 *
 * A native subagent delegation creates a **child session**, owned by the
 * runtime, at the parent's location, with `parentID` set. Nothing in the
 * Factory creates one, drives one or names one; they are discovered, and the
 * whole reason this type exists is that discovering them is not a thing that
 * happens once. The study produced a nested descendant — `alpha` under `beta`
 * under the root — and produced it *after* the root had reported success, so a
 * tree read at the start of an operation is a tree that is wrong by the end of
 * it.
 *
 * ## Why this is a type and not an array of ids
 *
 * Because two different parts of the Factory need two different things from
 * it, and both need it to be the same answer.
 *
 * Completion detection needs **membership**: which sessions' quiet has to hold
 * before the operation is over. Interruption needs membership *and* **order**:
 * the study measured that interrupting a root does not cascade — the root's
 * own model execution and shell processes stopped, and its descendant stayed
 * `running` with its background job outstanding — so an interruption that goes
 * parent-first tells a parent to stop and then interrupts a child the parent
 * might have been about to spawn another of. Children first is not a
 * preference; it is the only order in which the answer settles.
 *
 * ## The clock is the runtime's
 *
 * A continued session already has descendants from earlier prompts and they
 * are not this operation's. A child is admitted by the same rules evidence is
 * attributed by, which are {@see InvocationScope}'s: it was created by this
 * operation's own work, or this operation's own work delegated to it again.
 * That it is running is not enough, because an earlier prompt's background
 * work runs on in the same tree and wakes the same root. Every timestamp
 * compared here is one the runtime reported, because mixing two clocks to
 * decide what is historical is how last week's subagent becomes this
 * invocation's.
 */
final readonly class SessionTree
{
    /**
     * @param  array<int, string>  $ids  Every session of the operation, the root first.
     * @param  array<string, string>  $parents  Child session => the parent that owns it.
     */
    public function __construct(
        public array $ids,
        public array $parents,
        /** Which of them, from when, and on what basis. Never changed once it is here. */
        private InvocationScope $scope,
    ) {}

    /** One root session and nothing discovered under it yet. */
    public static function rootedAt(string $sessionId): self
    {
        $scope = new InvocationScope;
        $scope->admit($sessionId, InvocationScope::SUBMITTED);

        return new self([$sessionId], [], $scope);
    }

    /**
     * Grow a tree from what the runtime now reports.
     *
     * Recursive, repeated until it stops growing, so a nested descendant is
     * reached in the same pass as its parent. Jobs contribute too, and
     * frequently first: a subagent job names its parent in `sessionID` and its
     * child in `childSessionID`, says when the work was given, and is where a
     * brand-new descendant usually appears before the session list has caught
     * up with it.
     *
     * @param  array<string, NativeSession>  $sessions  The runtime's session list, by id.
     * @param  array<int, NativeJob>  $jobs  Every background job the runtime is carrying.
     * @param  int  $since  The runtime's own clock, as of the operation's anchor.
     * @param  array<string, array<string, int|null>>  $delegations  By delegating session, what its work delegated to.
     */
    public function expand(array $sessions, array $jobs, int $since, array $delegations = []): self
    {
        $scope = clone $this->scope;
        $parents = $this->parents;
        $listed = array_map(
            fn (NativeSession $session): array => ['parent' => $session->parentID, 'created' => $session->createdAt],
            $sessions,
        );

        do {
            $before = count($scope->sessions());

            foreach ($scope->sessions() as $parent) {
                $given = $delegations[$parent] ?? [];

                foreach ($jobs as $job) {
                    $child = $job->worksOn();

                    if ($child !== null && $job->sessionId === $parent && $job->outstanding()
                        && self::startedWithin($job, $scope->from($parent) ?? $since)) {
                        $given[$child] ??= $job->startedAt;
                    }
                }

                foreach ($scope->childrenOf($parent, $since, $given, $listed) as $child => $at) {
                    if ($scope->has($child)) {
                        continue;
                    }

                    if (($listed[$child]['created'] ?? null) === null) {
                        // Work that is known to be there and is not described
                        // yet is waited for. Evidence, which is read when
                        // nothing more will be learned, leaves it out.
                        $scope->admit($child, InvocationScope::DELEGATED, from: $at);
                    } elseif ($scope->admitChild($child, $since, $listed[$child]['created'], $at) !== null) {
                        continue;
                    }

                    $parents[$child] = $parent;
                }
            }

            foreach ($listed as $id => $session) {
                if ($session['created'] === null && $session['parent'] !== null
                    && $scope->has($session['parent']) && ! $scope->has($id)) {
                    $scope->admit($id, InvocationScope::DESCENDED);
                    $parents[$id] = $session['parent'];
                }
            }
        } while (count($scope->sessions()) > $before);

        return new self($scope->sessions(), $parents, $scope);
    }

    /**
     * Whether the runtime has touched a session, since the anchor, that this
     * tree does not explain.
     *
     * It may be an older descendant that was just delegated to again, which
     * only the delegating session's own records can say. It may as well be an
     * earlier invocation's work still running, or somebody else's entirely.
     *
     * @param  array<string, NativeSession>  $sessions
     * @param  array<int, NativeJob>  $jobs
     * @param  array<int, string>  $active
     */
    public function leavesUnexplained(array $sessions, array $jobs, array $active, int $since): bool
    {
        $busy = $active;

        foreach ($jobs as $job) {
            if ($job->outstanding() && $job->worksOn() !== null) {
                $busy[] = $job->worksOn();
            }
        }

        foreach ($sessions as $id => $session) {
            if (($session->updatedAt ?? $since) >= $since) {
                $busy[] = $id;
            }
        }

        return array_diff($busy, $this->ids) !== [];
    }

    /**
     * Whether a background job is this operation's.
     *
     * A job names the session that started it, and a root carries on being
     * the parent of whatever an earlier prompt left running in it. So the
     * session a job works on decides, and for a job that works on none, or on
     * one not yet known, when it was started.
     */
    public function owns(NativeJob $job, int $since): bool
    {
        $child = $job->worksOn();

        return ($child !== null && $this->has($child))
            || ($job->sessionId !== null && $this->has($job->sessionId)
                && self::startedWithin($job, $this->from($job->sessionId) ?? $since));
    }

    /** The runtime's clock as of which a session's work is this operation's, or null for all of it. */
    public function from(string $sessionId): ?int
    {
        return $this->scope->from($sessionId);
    }

    /** One the runtime does not date cannot be called somebody else's. */
    private static function startedWithin(NativeJob $job, int $from): bool
    {
        return $job->startedAt === null || $job->startedAt >= $from;
    }

    /**
     * Every session, deepest first, with the root last.
     *
     * The order interruption goes in, for the reason the study measured:
     * interrupting a parent does not interrupt its children, and a parent that
     * is still executing when its child is told to stop may delegate again.
     * Sessions at the same depth keep the order they were discovered in, so
     * two parallel subagents are interrupted in a stable order rather than an
     * arbitrary one.
     *
     * A session whose parent is not in the tree — one discovered through a job
     * whose parent chain was never completed — is treated as a child of the
     * root, which is the shallowest honest assumption and never puts it after
     * the root.
     *
     * @return array<int, string>
     */
    public function deepestFirst(): array
    {
        $ordered = $this->ids;

        usort($ordered, fn (string $a, string $b) => $this->depth($b) <=> $this->depth($a)
            ?: array_search($a, $this->ids, true) <=> array_search($b, $this->ids, true));

        return array_values($ordered);
    }

    /** How far below the root one session sits. */
    public function depth(string $sessionId): int
    {
        $depth = 0;
        $seen = [$sessionId => true];

        while (isset($this->parents[$sessionId])) {
            $sessionId = $this->parents[$sessionId];

            // A cycle cannot happen in a native session tree and is not
            // trusted not to: a malformed parent chain ends the walk rather
            // than the process.
            if (isset($seen[$sessionId])) {
                break;
            }

            $seen[$sessionId] = true;
            $depth++;
        }

        return $depth;
    }

    /** The sessions this tree has that another one did not. @return array<int, string> */
    public function beyond(self $earlier): array
    {
        return array_values(array_diff($this->ids, $earlier->ids));
    }

    /** Every session but the root. @return array<int, string> */
    public function descendants(): array
    {
        $root = $this->ids[0] ?? null;

        return array_values(array_filter($this->ids, fn (string $id) => $id !== $root));
    }

    public function has(string $sessionId): bool
    {
        return in_array($sessionId, $this->ids, true);
    }

    public function count(): int
    {
        return count($this->ids);
    }
}
