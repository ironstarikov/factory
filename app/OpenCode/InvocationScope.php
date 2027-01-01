<?php

namespace App\OpenCode;

/**
 * Which sessions, and which part of each, belong to one invocation.
 *
 * A session is admitted on a named basis or it is not admitted, and there is
 * no basis called "probably". Both sources of evidence are held against the
 * same scope, so an event and a persisted record about one step can never be
 * attributed differently.
 *
 * | Basis | What establishes it |
 * |---|---|
 * | `submitted_message` | The root, from this invocation's own submitted message onwards. |
 * | `created_for_submission` | The root, when its submitted message was not seen but the session was created to receive it. |
 * | `delegated` | Created by a delegation this invocation's own work made. |
 * | `resumed` | It existed before, and this invocation's own work delegated to it again. Only from that call onwards. |
 * | `descended` | Created during this invocation by a session already admitted, and no surviving record of the call. |
 *
 * The last three are decided here, by {@see self::childrenOf()} and
 * {@see self::admitChild()}, for everything that asks the runtime: detecting
 * completion, interrupting, and reading evidence afterwards. What one of them
 * waits for is therefore what another stops and what the third attributes.
 *
 * Boundaries inside a session are the runtime's clock, or a position in the
 * event journal, and never the Factory's own time.
 */
final class InvocationScope
{
    public const SUBMITTED = 'submitted_message';

    public const CREATED = 'created_for_submission';

    public const DELEGATED = 'delegated';

    public const RESUMED = 'resumed';

    public const DESCENDED = 'descended';

    /** @var array<string, array{basis: string, from: int|null, until: int|null, after: int|null, before: int|null}> */
    private array $sessions = [];

    /**
     * Admit a session. The first basis it was admitted on is the one it keeps.
     *
     * @param  int|null  $from  The runtime's clock as of which its work is this invocation's, or null for all of it.
     * @param  int|null  $until  The runtime's clock as of which it no longer is.
     * @param  int|null  $after  The same boundary as a position in the event journal, when that is what is known.
     * @param  int|null  $before  And the position at which it ends.
     */
    public function admit(
        string $sessionId,
        string $basis,
        ?int $from = null,
        ?int $until = null,
        ?int $after = null,
        ?int $before = null,
    ): void {
        $this->sessions[$sessionId] ??= compact('basis', 'from', 'until', 'after', 'before');
    }

    /**
     * Every session that persisted model steps delegated to, and when first.
     *
     * @param  iterable<NativeRecord>  $records  Of one session, and only this invocation's.
     * @return array<string, int|null>
     */
    public static function delegationsIn(iterable $records): array
    {
        $delegations = [];

        foreach ($records as $record) {
            foreach ($record->tools as $tool) {
                if (isset($tool['child_session'])) {
                    $delegations[$tool['child_session']] ??= $tool['created'] ?? $record->createdAt;
                }
            }
        }

        return $delegations;
    }

    /**
     * Every session an admitted session gave work to during the invocation.
     *
     * @param  int  $boundary  The runtime's clock as of the submitted message.
     * @param  array<string, int|null>  $delegations  What the parent's own work is known to have delegated, and when.
     * @param  array<string, array{parent: string|null, created: int|null}>  $sessions  Every session the runtime lists.
     * @return array<string, int|null> The session, and when it was delegated to if a delegation names it.
     */
    public function childrenOf(string $parent, int $boundary, array $delegations, array $sessions): array
    {
        foreach ($sessions as $id => $session) {
            if ($session['parent'] === $parent
                && $session['created'] !== null
                && $session['created'] >= ($this->from($parent) ?? $boundary)) {
                $delegations[$id] ??= null;
            }
        }

        return $delegations;
    }

    /**
     * Admit one of those, or say why it cannot be.
     *
     * One created since the boundary is the invocation's altogether. One that
     * is older is the invocation's from the delegation on, and without a
     * delegation to date it from it is not admitted at all.
     */
    public function admitChild(string $child, int $boundary, ?int $createdAt, ?int $delegatedAt): ?string
    {
        if ($createdAt === null) {
            return 'creation_time_unknown';
        }

        if ($createdAt >= $boundary) {
            $this->admit($child, $delegatedAt === null ? self::DESCENDED : self::DELEGATED);
        } elseif ($delegatedAt !== null) {
            $this->admit($child, self::RESUMED, from: $delegatedAt);
        } else {
            return 'delegation_time_unknown';
        }

        return null;
    }

    public function has(string $sessionId): bool
    {
        return isset($this->sessions[$sessionId]);
    }

    /**
     * Whether one thing that happened in a session is this invocation's.
     *
     * A boundary that cannot be compared against is not one that was passed.
     */
    public function covers(string $sessionId, ?int $at, ?int $position = null): bool
    {
        $session = $this->sessions[$sessionId] ?? null;

        return $session !== null
            && ($session['from'] === null || ($at !== null && $at >= $session['from']))
            && ($session['until'] === null || ($at !== null && $at < $session['until']))
            && ($session['after'] === null || ($position !== null && $position > $session['after']))
            && ($session['before'] === null || ($position !== null && $position < $session['before']));
    }

    /** Whether all of a session is this invocation's, rather than its latest part. */
    public function whole(string $sessionId): bool
    {
        $session = $this->sessions[$sessionId] ?? null;

        return $session !== null && array_filter($session, is_int(...)) === [];
    }

    public function basis(string $sessionId): ?string
    {
        return $this->sessions[$sessionId]['basis'] ?? null;
    }

    public function from(string $sessionId): ?int
    {
        return $this->sessions[$sessionId]['from'] ?? null;
    }

    /** @return array<int, string> */
    public function sessions(): array
    {
        return array_keys($this->sessions);
    }
}
