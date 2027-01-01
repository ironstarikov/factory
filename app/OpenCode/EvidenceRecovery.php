<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Closure;
use Throwable;

/**
 * Reads what the runtime persisted about one invocation, while it still can.
 *
 * Called after execution has ended and before the server is stopped. It reads
 * and only reads: nothing is submitted, resumed, interrupted or started, and a
 * runtime that does not answer is not restarted to make it.
 *
 * ## Where the invocation begins
 *
 * At its own submitted message, found by the identifier the Factory named
 * before sending it, in the runtime's own record order. Everything before it
 * is history. If the message is not there, **nothing is attributed**, whatever
 * else the session contains. A second submission after it ends the invocation
 * the same way: what follows that is somebody else's.
 *
 * ## How descendants are found
 *
 * From two directions, neither of which needs an event to have been seen.
 * Every session the runtime updated since the boundary is listed, and every
 * delegation this invocation's own steps made names the session it went to.
 * The second is what finds a session that existed before: a parent can
 * delegate to an old descendant again, and completion detection, which goes by
 * creation time, was measured not to notice.
 *
 * ## It cannot affect the work
 *
 * It is bounded as a whole and per request, and it never raises.
 */
class EvidenceRecovery
{
    public function __construct(
        private readonly NativeHistory $history,
        private readonly OpenCodeConfiguration $configuration,
    ) {}

    /** @param  (Closure(): void)|null  $between  Called between native reads. It must return promptly. */
    public function recover(
        PreparedWorkspace $prepared,
        RunningServer $running,
        PromptSubmission $submission,
        ?Closure $between = null,
    ): PersistedEvidence {
        $evidence = new PersistedEvidence;
        $startedAt = hrtime(true);
        $seconds = max(1, (int) config('factory.opencode.reconciliation.deadline'));
        $perRequest = max(1, (int) config('factory.opencode.invocation.request_timeout'));

        $ask = function (Closure $request) use ($evidence, $startedAt, $seconds, $perRequest, $between): mixed {
            if ($between !== null) {
                $between();
            }

            $remaining = $seconds - (hrtime(true) - $startedAt) / 1_000_000_000;

            if ($remaining <= 0) {
                throw OpenCodeException::reconciliationDeadlineReached();
            }

            $evidence->requests++;
            $answer = $request((int) min($perRequest, ceil($remaining)));
            $evidence->available = true;

            return $answer;
        };

        try {
            $secrets = $this->configuration->deliveredSecrets($running->connection);

            $this->walk(
                $evidence,
                $submission,
                fn (string $id): ?NativeRecord => $ask(
                    fn (int $timeout) => $this->history->session($prepared, $running, $id, $secrets, $timeout),
                ),
                fn (?string $cursor): array => $ask(
                    fn (int $timeout) => $this->history->sessions($prepared, $running, $cursor, $secrets, $timeout),
                ),
                fn (string $id, bool $newestFirst, ?string $cursor): array => $ask(
                    fn (int $timeout) => $this->history->messages(
                        $prepared, $running, $id, $newestFirst, $cursor, $secrets, $timeout,
                    ),
                ),
            );
        } catch (Throwable $e) {
            // What was read is kept. A message is never recorded, only a name.
            $evidence->incomplete(match (true) {
                $e instanceof OpenCodeException => $e->type ?? 'recovery_failed',
                $e instanceof WorkspaceException => 'workspace_unavailable',
                default => 'recovery_failed',
            });
        }

        $evidence->elapsedMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return $evidence;
    }

    /**
     * @param  Closure(string): ?NativeRecord  $session
     * @param  Closure(?string): array{records: array<int, NativeRecord>, unreadable: int, next: string|null}  $sessions
     * @param  Closure(string, bool, ?string): array{records: array<int, NativeRecord>, unreadable: int, next: string|null}  $messages
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function walk(
        PersistedEvidence $evidence,
        PromptSubmission $submission,
        Closure $session,
        Closure $sessions,
        Closure $messages,
    ): void {
        $root = (string) $submission->sessionId;
        $row = $session($root);

        if ($row === null) {
            $evidence->refuted = true;
            $evidence->incomplete('session_not_persisted');

            return;
        }

        $evidence->sessions[$root] = $row;
        $this->readRoot($evidence, $submission, $root, $messages);

        if ($evidence->boundary === null) {
            return;
        }

        $this->list($evidence, $sessions);
        $waiting = [$root];

        while (($parent = array_shift($waiting)) !== null) {
            foreach ($this->childrenOf($evidence, $parent) as $child => $delegatedAt) {
                if ($evidence->scope->has($child)) {
                    continue;
                }

                $evidence->sessions[$child] ??= $session($child);

                if ($this->admit($evidence, $parent, $child, $delegatedAt)) {
                    $waiting[] = $child;
                    $this->readDescendant($evidence, $child, $messages);
                }
            }
        }

        $this->reportStrangers($evidence);
    }

    /*
    |--------------------------------------------------------------------------
    | The submitted message
    |--------------------------------------------------------------------------
    */

    /**
     * Read the root as far as this invocation's own beginning.
     *
     * A session created for the invocation is read from its start, and a
     * continued one from its end: the history of a long conversation is not
     * this invocation's and is not fetched.
     */
    private function readRoot(
        PersistedEvidence $evidence,
        PromptSubmission $submission,
        string $root,
        Closure $messages,
    ): void {
        $names = array_filter([$submission->messageId, $submission->requestedMessageId]);
        $submitted = fn (NativeRecord $record): bool => $record->kind === NativeRecord::SUBMISSION
            && in_array($record->id, $names, true);

        $records = [];
        $ended = false;

        try {
            $ended = $this->read(
                $evidence, $root, $submission->continued, $submission->continued ? $submitted : null, $records, $messages,
            );
        } finally {
            if ($submission->continued) {
                $records = array_reverse($records);
            }

            $begins = array_find_key($records, $submitted);

            if ($begins === null || $records[$begins]->createdAt === null) {
                // Read to the end and absent is a different fact from not
                // read far enough, and only the first contradicts anybody.
                $evidence->refuted = $ended;
                $evidence->incomplete($ended ? 'submission_not_found' : 'submission_not_reached');
                $evidence->unattributed[$root] = $ended ? 'submission_not_found' : 'submission_not_reached';
            } else {
                $evidence->boundary = $records[$begins]->createdAt;
                $records = array_slice($records, $begins + 1);
                $ends = array_find_key(
                    $records, fn (NativeRecord $record): bool => $record->kind === NativeRecord::SUBMISSION,
                );

                if ($ends !== null) {
                    $evidence->incomplete('later_submission');
                    $evidence->unattributed[$root] = 'later_submission';
                }

                $evidence->scope->admit(
                    $root,
                    InvocationScope::SUBMITTED,
                    from: $submission->continued ? $evidence->boundary : null,
                    until: $ends === null ? null : $records[$ends]->createdAt,
                );
                $evidence->records[$root] = $ends === null ? $records : array_slice($records, 0, $ends);
                $evidence->read[$root] = $ended ? PersistedEvidence::COMPLETE : PersistedEvidence::PARTIAL;
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Descendants
    |--------------------------------------------------------------------------
    */

    /** Every session updated since the boundary, whether or not anything ever announced it. */
    private function list(PersistedEvidence $evidence, Closure $sessions): void
    {
        $cursor = null;

        do {
            $page = $sessions($cursor);
            $cursor = $page['next'];
            $current = false;

            if ($page['unreadable'] > 0) {
                $evidence->incomplete('unreadable_record');
            }

            foreach ($page['records'] as $row) {
                if (($row->fields['updated'] ?? PHP_INT_MAX) >= $evidence->boundary) {
                    $evidence->sessions[$row->id] ??= $row;
                    $current = true;
                }
            }
            // Most recently updated first, so a page with nothing current on
            // it is followed by nothing current.
        } while ($cursor !== null && $current);
    }

    /**
     * Every session one session of this invocation gave work to.
     *
     * @return array<string, int|null> The session, and when it was first delegated to if a delegation names it.
     */
    private function childrenOf(PersistedEvidence $evidence, string $parent): array
    {
        $children = [];

        foreach ($evidence->records[$parent] ?? [] as $step) {
            foreach ($step->tools as $tool) {
                if (isset($tool['child_session'])) {
                    $children[$tool['child_session']] ??= $tool['created'] ?? $step->createdAt;
                }
            }
        }

        foreach ($evidence->sessions as $id => $row) {
            if (($row->fields['parent_session'] ?? null) === $parent
                && $row->createdAt !== null
                && $row->createdAt >= ($evidence->scope->from($parent) ?? $evidence->boundary)) {
                $children[$id] ??= null;
            }
        }

        return $children;
    }

    private function admit(PersistedEvidence $evidence, string $parent, string $child, ?int $delegatedAt): bool
    {
        $row = $evidence->sessions[$child] ?? null;
        $because = null;

        if ($row === null) {
            unset($evidence->sessions[$child]);
            $because = 'session_not_persisted';
        } elseif ($row->createdAt === null) {
            $because = 'creation_time_unknown';
        } elseif ($row->createdAt >= $evidence->boundary) {
            $evidence->scope->admit(
                $child, $delegatedAt === null ? InvocationScope::DESCENDED : InvocationScope::DELEGATED,
            );
        } elseif ($delegatedAt !== null) {
            $evidence->scope->admit($child, InvocationScope::RESUMED, from: $delegatedAt);
        } else {
            $because = 'delegation_time_unknown';
        }

        if ($because !== null) {
            $evidence->incomplete($because);
            $evidence->unattributed[$child] = $because;

            return false;
        }

        $evidence->read[$child] = PersistedEvidence::UNREAD;

        return true;
    }

    /** Read a descendant: all of one this invocation created, and the end of one it resumed. */
    private function readDescendant(PersistedEvidence $evidence, string $child, Closure $messages): void
    {
        $from = $evidence->scope->from($child);
        $records = [];
        $ended = false;

        try {
            $ended = $this->read(
                $evidence, $child, $from !== null,
                $from === null ? null : fn (NativeRecord $record): bool => ($record->createdAt ?? $from) < $from,
                $records, $messages,
            );
        } finally {
            if ($from !== null) {
                // From the delegation's own message onwards, exactly.
                $records = array_reverse($records);
                $begins = array_find_key($records, fn (NativeRecord $record): bool => $record->createdAt !== null
                    && $record->createdAt >= $from
                    && $record->kind === NativeRecord::SUBMISSION);

                if ($begins === null) {
                    $evidence->incomplete('resumed_work_not_found');
                }

                $records = $begins === null ? [] : array_slice($records, $begins);
            }

            $evidence->records[$child] = $records;
            $evidence->read[$child] = match (true) {
                $ended => PersistedEvidence::COMPLETE,
                $records === [] => PersistedEvidence::UNREAD,
                default => PersistedEvidence::PARTIAL,
            };
        }
    }

    /** Name every session that did something during the invocation and is not known to be part of it. */
    private function reportStrangers(PersistedEvidence $evidence): void
    {
        foreach ($evidence->sessions as $id => $row) {
            if (! $evidence->scope->has($id) && ! isset($evidence->unattributed[$id])) {
                $evidence->incomplete('unattributed_session');
                $evidence->unattributed[$id] = isset($row->fields['parent_session'])
                    ? 'active_without_a_known_delegation'
                    : 'not_a_descendant_of_this_invocation';
            }
        }
    }

    /**
     * Read one session's records into `$records`, as far as `$enough`.
     *
     * Filled by reference and page by page, so that a read that fails or runs
     * out of time leaves its caller what it had.
     *
     * @param  (Closure(NativeRecord): bool)|null  $enough
     * @param  array<int, NativeRecord>  $records
     * @return bool Whether everything that was asked for was read.
     */
    private function read(
        PersistedEvidence $evidence,
        string $sessionId,
        bool $newestFirst,
        ?Closure $enough,
        array &$records,
        Closure $messages,
    ): bool {
        $cursor = null;
        $seen = [];

        do {
            try {
                $page = $messages($sessionId, $newestFirst, $cursor);
            } catch (OpenCodeException $e) {
                if ($e->type !== 'native_history_unreadable') {
                    throw $e;
                }

                // One session that will not be read says nothing about the
                // next. A runtime that has stopped answering does.
                $evidence->incomplete($e->type);

                return false;
            }

            if ($page['unreadable'] > 0) {
                $evidence->incomplete('unreadable_record');
            }

            foreach ($page['records'] as $record) {
                if (! isset($seen[$record->id])) {
                    $seen[$record->id] = true;
                    $records[] = $record;
                }

                if ($enough !== null && $enough($record)) {
                    return true;
                }
            }

            $cursor = $page['next'];
        } while ($cursor !== null);

        return true;
    }
}
