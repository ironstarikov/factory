<?php

namespace App\OpenCode;

/**
 * One workspace barred from further engineering execution because nobody can
 * say what is running inside its container, or because a repository credential
 * was, or may have been, left in it.
 *
 * This is what the Factory does instead of guessing. An interruption that
 * could not establish that execution stopped leaves a container in a state
 * with exactly two possibilities — nothing is running, or an engineering agent
 * is still changing the checkout — and they are indistinguishable from
 * outside. Starting a second server into the second of those would put two
 * runtimes on one native data directory with one of them mid-edit; reporting
 * the request finished would report work as done that may still be happening.
 * So neither is done, and the workspace stops instead.
 *
 * ## What a hold deliberately does not do
 *
 * It does not remove the container. It does not discard the workspace, the
 * checkout, the native session database or the server's own log. It does not
 * expire, decay, or release itself after a while, and nothing retries past it.
 * **The evidence is the point**: a human resolving this needs the container
 * exactly as the Factory left it, including whatever is still running in it,
 * and a hold that tidied up after itself would destroy the only thing that can
 * answer the question it exists to raise.
 *
 * `docker stop` on the container is the one guaranteed boundary, and it is
 * deliberately not taken automatically. It is an administrative act, through
 * the existing workspace release, after a human has looked.
 *
 * ## It is a refusal, not a status
 *
 * Every entry point to engineering execution reads it and refuses: starting a
 * private server, and submitting a prompt. An unreadable hold refuses too,
 * because an unreadable hold is not an absent one.
 */
final readonly class ExecutionHold
{
    /** A repository credential was found in the container after publishing. */
    public const CREDENTIAL_FOUND = 'credential_found';

    /** Whether one was left there could not be established. */
    public const CREDENTIAL_UNCERTAIN = 'credential_uncertain';

    public function __construct(
        public string $workspaceId,
        /** The container whose execution state is in question. */
        public string $containerId,
        /** Why this workspace is held, as one plain sentence. */
        public string $reason,
        /** What produced it: an interruption state (uncertain, or a confirmed stop with survivors), or one of the above. */
        public string $state,
        /** The root session of the operation that could not be established stopped. */
        public ?string $rootSessionId = null,
        /** Every session of its tree. @var array<int, string> */
        public array $sessionIds = [],
        /** Processes the container's init adopted while the Factory was stopping it. @var array<int, int> */
        public array $residualPids = [],
        /** What could not be established, as plain sentences. @var array<int, string> */
        public array $notes = [],
        /** When it was placed, as a Unix timestamp on the Factory host. */
        public ?int $placedAt = null,
    ) {}

    /**
     * Read one hold back off disk.
     *
     * Nothing is required beyond the workspace, the container and a reason: a
     * record written by an older version of this file still refuses, and a
     * hold that failed to parse into a refusal would be a hold that let work
     * through.
     *
     * @param  array<mixed>  $record
     */
    public static function fromArray(array $record, string $workspaceId): self
    {
        return new self(
            workspaceId: is_string($record['workspace_id'] ?? null) ? $record['workspace_id'] : $workspaceId,
            containerId: is_string($record['container_id'] ?? null) ? $record['container_id'] : 'not recorded',
            reason: is_string($record['reason'] ?? null) ? $record['reason'] : 'no reason was recorded with it',
            state: is_string($record['state'] ?? null) ? $record['state'] : 'uncertain',
            rootSessionId: is_string($record['root_session_id'] ?? null) ? $record['root_session_id'] : null,
            sessionIds: self::strings($record['sessions'] ?? []),
            residualPids: array_values(array_filter(
                array_map(intval(...), is_array($record['residual_pids'] ?? null) ? $record['residual_pids'] : []),
                fn (int $pid) => $pid > 0,
            )),
            notes: self::strings($record['notes'] ?? []),
            placedAt: is_int($record['placed_at'] ?? null) ? $record['placed_at'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => $this->containerId,
            'reason' => $this->reason,
            'state' => $this->state,
            'root_session_id' => $this->rootSessionId,
            'sessions' => $this->sessionIds,
            'residual_pids' => $this->residualPids,
            'notes' => $this->notes,
            'placed_at' => $this->placedAt,
        ];
    }

    public function shortContainerId(): string
    {
        return substr($this->containerId, 0, 12);
    }

    /** Whether this is about a credential rather than about something still running. */
    public function concernsCredential(): bool
    {
        return in_array($this->state, [self::CREDENTIAL_FOUND, self::CREDENTIAL_UNCERTAIN], true);
    }

    /** The same hold, with one more thing to know before releasing it. */
    public function withNote(string $note): self
    {
        return new self(...[...get_object_vars($this), 'notes' => [...$this->notes, $note]]);
    }

    /** What an operator is told when something is refused because of this. */
    public function refusal(): string
    {
        if ($this->concernsCredential()) {
            return sprintf(
                '%s. Replace that credential before releasing this. Nothing has been removed or revoked: the '
                    .'container, the checkout and the native session state are exactly as they were.',
                rtrim($this->reason, '. '),
            );
        }

        return sprintf(
            '%s. It was placed because engineering execution could not be established stopped (%s)%s. Nothing has '
                .'been removed: the container, the checkout and the native session state are exactly as they were.',
            rtrim($this->reason, '. '),
            $this->state,
            $this->residualPids === []
                ? ''
                : sprintf(', with process(es) %s in the container unaccounted for', implode(', ', $this->residualPids)),
        );
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => $this->shortContainerId(),
            'state' => $this->state,
            'root_session_id' => $this->rootSessionId ?? 'none recorded',
            'sessions' => $this->sessionIds === [] ? 'none recorded' : implode(', ', $this->sessionIds),
            'residual_pids' => $this->residualPids === [] ? 'none' : implode(', ', $this->residualPids),
            'placed_at' => $this->placedAt === null ? 'not recorded' : date('c', $this->placedAt),
            'reason' => $this->reason,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /**
     * @return array<int, string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, fn (mixed $entry) => is_string($entry) && $entry !== ''))
            : [];
    }
}
