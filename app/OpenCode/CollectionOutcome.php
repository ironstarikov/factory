<?php

namespace App\OpenCode;

/**
 * How much of an invocation's native event stream was collected.
 *
 * A statement about the evidence and never about the work. An execution that
 * succeeded may have an incomplete collection, and one that failed may have a
 * complete one; neither is allowed to colour the other, and nothing that
 * judges an invocation reads this.
 *
 * **Complete** means the runtime confirmed the subscription before the prompt
 * was sent, that one subscription lasted until the Factory itself stopped the
 * server, and that nothing observable is missing: every frame was readable,
 * and every gap in the runtime's numbering is accounted for. It is the
 * strongest claim the native stream supports and it is not a proof — see
 * {@see EventSequences} for what numbering cannot show.
 *
 * **Incomplete** carries every reason. A subscription that was lost and opened
 * again is incomplete: the runtime replays nothing.
 */
final readonly class CollectionOutcome
{
    /** Collection began and has not said how it ended. */
    public const COLLECTING = 'collecting';

    public const COMPLETE = 'complete';

    public const INCOMPLETE = 'incomplete';

    /** No subscription was ever confirmed, so there is no evidence at all. */
    public const UNAVAILABLE = 'unavailable';

    /**
     * @param  array<int, string>  $reasons
     * @param  array<string, int>  $counts
     * @param  array<int, array<string, mixed>>  $gaps
     */
    public function __construct(
        public string $state,
        /** Every reason this is not complete, as stable slugs. */
        public array $reasons = [],
        /** What arrived and what became of it, by kind. */
        public array $counts = [],
        /** Every number still missing from the runtime's own sequences. */
        public array $gaps = [],
        /** Where the evidence is, when any was written. */
        public ?string $journal = null,
        /** Whether every transport process this started was confirmed gone. */
        public bool $transportReleased = true,
    ) {}

    /**
     * What the journal of an invocation says for itself.
     *
     * How an interrupted collection is read: the process that would have
     * reported it is gone, and the file is what it left. A journal that was
     * never closed is incomplete, always, and its counts are what survived.
     */
    public static function fromJournal(string $invocationId): ?self
    {
        $path = EventJournal::pathFor($invocationId);

        if (! is_file($path)) {
            return null;
        }

        $counts = ['recorded' => 0];
        $reasons = ['never_closed'];
        $subscribed = false;

        foreach (EventJournal::read($path) as $record) {
            switch ($record['record'] ?? null) {
                case null:
                    $reasons[] = 'torn_record';
                    break;
                case 'closed':
                    return new self(
                        state: (string) ($record['state'] ?? self::INCOMPLETE),
                        reasons: (array) ($record['reasons'] ?? []),
                        counts: (array) ($record['counts'] ?? []),
                        gaps: (array) ($record['gaps'] ?? []),
                        journal: $path,
                        transportReleased: (bool) ($record['transport_released'] ?? false),
                    );
                case 'event':
                    $counts['recorded']++;
                    break;
                case 'subscribed':
                    $subscribed = true;
                    break;
                case 'incomplete':
                    $reasons[] = (string) ($record['reason'] ?? 'unstated');
                    break;
            }
        }

        return new self(
            state: $subscribed ? self::INCOMPLETE : self::UNAVAILABLE,
            reasons: array_values(array_unique($reasons)),
            counts: $counts,
            journal: $path,
            transportReleased: false,
        );
    }

    public function complete(): bool
    {
        return $this->state === self::COMPLETE;
    }

    /** One sentence for an operator. */
    public function summary(): string
    {
        return sprintf(
            '%s — %d event(s) recorded%s',
            $this->state,
            $this->counts['recorded'] ?? 0,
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
            'gaps' => $this->gaps,
            'transport_released' => $this->transportReleased,
        ];
    }
}
