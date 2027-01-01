<?php

namespace App\OpenCode;

/**
 * How far an invocation's evidence was reconciled with what the runtime kept.
 *
 * A statement about the evidence and never about the work, like
 * {@see CollectionOutcome} and beside it. It does not change that one: a
 * collection that lost events is still incomplete when every step they
 * described has been recovered, because the events were not.
 *
 * **Reconciled** means the submitted message was found, every session it led
 * to was read in full, the two sources agree wherever both spoke, and nothing
 * that happened is left without an owner or without its usage. **Incomplete**
 * carries every reason. **Unavailable** means the runtime could not be read at
 * all, and the record holds what the events said and nothing more.
 */
final readonly class ReconciliationOutcome
{
    /** Persisted state is being read, and nothing has said how that ended. */
    public const RECONCILING = 'reconciling';

    public const RECONCILED = 'reconciled';

    public const INCOMPLETE = 'incomplete';

    public const UNAVAILABLE = 'unavailable';

    /**
     * @param  array<int, string>  $reasons
     * @param  array<string, mixed>  $counts
     */
    public function __construct(
        public string $state,
        /** Every reason this is not reconciled, as stable slugs. */
        public array $reasons = [],
        /** Sessions, steps and tools by where the evidence for them came from. */
        public array $counts = [],
        /** Where the evidence record is, when one was written. */
        public ?string $record = null,
        /** The digest of that record, which ties the file to the invocation. */
        public ?string $sha256 = null,
        public int $requests = 0,
        public int $elapsedMs = 0,
    ) {}

    public function reconciled(): bool
    {
        return $this->state === self::RECONCILED;
    }

    /** One sentence for an operator. */
    public function summary(): string
    {
        $steps = (array) ($this->counts['steps'] ?? []);

        return sprintf(
            '%s — %d model step(s), %d of them recovered from persisted state%s',
            $this->state,
            array_sum($steps),
            $steps[EvidenceReconciliation::RECOVERED] ?? 0,
            $this->reasons === [] ? '' : ' ('.implode(', ', $this->reasons).')',
        );
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'state' => $this->state,
            'reasons' => $this->reasons,
            'counts' => $this->counts,
            'recorded' => $this->record !== null,
            'sha256' => $this->sha256,
            'requests' => $this->requests,
            'elapsed_ms' => $this->elapsedMs,
        ];
    }
}
