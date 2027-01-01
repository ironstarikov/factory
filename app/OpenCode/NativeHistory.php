<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * What the runtime persisted, read a page at a time through its own API.
 *
 * Nothing unfiltered leaves this class. A page of messages is a page of
 * prompts and tool output, so each is reduced to {@see NativeRecord}s before
 * it is returned, and the answer itself is dropped here. OpenCode's database
 * is never opened: these are the same routes everything else reads.
 *
 * Paging was measured and is not what it looks like. A page's `next` cursor is
 * present on the last page too, so the end is a page with fewer records than
 * were asked for. The runtime refuses more than 200 messages at once.
 */
class NativeHistory
{
    private const MAX_PAGE = 200;

    public function __construct(
        private readonly OpenCodeTransport $transport,
    ) {}

    /**
     * One session, or null when the runtime says it does not have it.
     *
     * @param  array<int, string>  $secrets
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function session(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $sessionId,
        array $secrets,
        int $timeout,
    ): ?NativeRecord {
        $body = $this->read($prepared, $running, '/api/session/'.$this->identifier($sessionId), [], $timeout);

        return $body === null ? null : NativeRecord::session(EffectiveConfiguration::payload($body), $secrets);
    }

    /**
     * One page of every session the runtime holds, most recently updated first.
     *
     * @param  array<int, string>  $secrets
     * @return array{records: array<int, NativeRecord>, unreadable: int, next: string|null}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function sessions(
        PreparedWorkspace $prepared,
        RunningServer $running,
        ?string $cursor,
        array $secrets,
        int $timeout,
    ): array {
        return $this->page(
            $this->read($prepared, $running, '/api/session', $this->paging($cursor, []), $timeout)
                ?? throw OpenCodeException::nativeHistoryUnreadable('/api/session'),
            fn (array $entry): ?NativeRecord => NativeRecord::session($entry, $secrets),
        );
    }

    /**
     * One page of a session's records, in the order the runtime recorded them.
     *
     * That order is the runtime's own and is the only one that is right:
     * identifiers are not monotonic within a session, because a background
     * result is numbered when it is promised and recorded when it arrives.
     *
     * @param  bool  $newestFirst  Which end to begin from. A cursor keeps the direction it was issued for.
     * @param  array<int, string>  $secrets
     * @return array{records: array<int, NativeRecord>, unreadable: int, next: string|null}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function messages(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $sessionId,
        bool $newestFirst,
        ?string $cursor,
        array $secrets,
        int $timeout,
    ): array {
        $path = '/api/session/'.$this->identifier($sessionId).'/message';

        return $this->page(
            $this->read(
                $prepared, $running, $path, $this->paging($cursor, ['order' => $newestFirst ? 'desc' : 'asc']), $timeout,
            ) ?? throw OpenCodeException::nativeHistoryUnreadable($path),
            fn (array $entry): ?NativeRecord => NativeRecord::message($entry, $secrets),
        );
    }

    /**
     * Every session that one session's own work delegated to since a moment.
     *
     * Read from the newest record back. The submitted message itself ends the
     * reading wherever it stands in the order, and a later submission in the
     * same session ends the invocation: what follows that is not its work.
     *
     * @param  int  $from  The runtime's clock: the submitted message of a root, or the delegation to a descendant.
     * @param  bool  $submitted  Whether that moment is a submission to this session, as it is for a root.
     * @return array<string, int|null> The session, and when it was first delegated to.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function delegations(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $sessionId,
        int $from,
        bool $submitted,
        int $timeout,
    ): array {
        $records = [];
        $cursor = null;

        do {
            // Nothing read here is kept beyond session identifiers and times,
            // so there is no value a secret could be withheld from.
            $page = $this->messages($prepared, $running, $sessionId, true, $cursor, [], $timeout);
            $cursor = $page['next'];

            foreach ($page['records'] as $record) {
                $submission = $submitted && $record->kind === NativeRecord::SUBMISSION;

                if ($submission && $record->createdAt !== null && $record->createdAt <= $from) {
                    break 2;
                }

                if ($submission) {
                    $records = [];
                } elseif (! $submitted && ($record->createdAt ?? $from) < $from) {
                    break 2;
                } else {
                    $records[] = $record;
                }
            }
        } while ($cursor !== null);

        return InvocationScope::delegationsIn(array_reverse($records));
    }

    /**
     * @param  array<string, string>  $first  What only the first page is asked.
     * @return array<string, string>
     */
    private function paging(?string $cursor, array $first): array
    {
        return ['limit' => (string) $this->pageSize()] + ($cursor === null ? $first : ['cursor' => $cursor]);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<mixed>|null Null when the runtime answered that there is no such thing.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function read(
        PreparedWorkspace $prepared,
        RunningServer $running,
        string $path,
        array $query,
        int $timeout,
    ): ?array {
        $response = $this->transport->request(
            $prepared, $running->connection, 'GET', $path, query: $query, timeout: $timeout,
        );

        if ($response->status === 404) {
            return null;
        }

        $body = $response->successful ? $response->json() : null;

        return $body ?? throw OpenCodeException::nativeHistoryUnreadable($path);
    }

    /**
     * @param  array<mixed>  $body
     * @param  callable(array<mixed>): ?NativeRecord  $read
     * @return array{records: array<int, NativeRecord>, unreadable: int, next: string|null}
     */
    private function page(array $body, callable $read): array
    {
        $entries = EffectiveConfiguration::payload($body);
        $records = [];
        $unreadable = 0;

        foreach ($entries as $entry) {
            $record = is_array($entry) ? $read($entry) : null;

            if ($record === null) {
                $unreadable++;
            } else {
                $records[] = $record;
            }
        }

        $next = $body['cursor']['next'] ?? null;

        return [
            'records' => $records,
            'unreadable' => $unreadable,
            'next' => is_string($next) && $next !== '' && count($entries) >= $this->pageSize() ? $next : null,
        ];
    }

    /** @throws OpenCodeException */
    private function identifier(string $sessionId): string
    {
        return NativeSession::validIdentifier($sessionId)
            ? $sessionId
            : throw OpenCodeException::invalidSessionIdentifier($sessionId);
    }

    private function pageSize(): int
    {
        return min(self::MAX_PAGE, max(1, (int) config('factory.opencode.reconciliation.page_size')));
    }
}
