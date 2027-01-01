<?php

namespace App\OpenCode;

/**
 * What the runtime had persisted about one invocation, as far as it was read.
 *
 * Filled in by {@see EvidenceRecovery} as it goes, so that a recovery that
 * stops half way leaves everything up to that point and says where it stopped.
 * Everything in {@see self::$records} has already been attributed; what could
 * not be is named in {@see self::$unattributed} and its contents are not kept.
 */
final class PersistedEvidence
{
    public const COMPLETE = 'complete';

    public const PARTIAL = 'partial';

    public const UNREAD = 'unread';

    public readonly InvocationScope $scope;

    /** Whether the runtime answered anything at all. */
    public bool $available = false;

    /** When the submitted message was recorded, on the runtime's clock. Null until it is found. */
    public ?int $boundary = null;

    /** Whether the whole session was read and the submitted message is not in it. */
    public bool $refuted = false;

    /** @var array<string, NativeRecord> */
    public array $sessions = [];

    /** How much of each admitted session was read. @var array<string, string> */
    public array $read = [];

    /** This invocation's records only, by session, in the runtime's order. @var array<string, array<int, NativeRecord>> */
    public array $records = [];

    /** Sessions with evidence nobody could attribute, and why. @var array<string, string> */
    public array $unattributed = [];

    public int $requests = 0;

    public int $elapsedMs = 0;

    /** @var array<string, true> */
    private array $reasons = [];

    public function __construct()
    {
        $this->scope = new InvocationScope;
    }

    /** Persisted state that nobody could have read. */
    public static function unavailable(string $reason): self
    {
        $evidence = new self;
        $evidence->incomplete($reason);

        return $evidence;
    }

    /** Record, once, why this is not everything. */
    public function incomplete(string $reason): void
    {
        $this->reasons[$reason] = true;
    }

    /** @return array<int, string> */
    public function reasons(): array
    {
        return array_keys($this->reasons);
    }
}
