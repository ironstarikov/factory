<?php

namespace App\OpenCode;

use Closure;
use Throwable;

/**
 * One invocation's native events, collected while it is being supervised.
 *
 * There is no second process and no thread. Supervision already alternates
 * between short requests and short pauses, and {@see self::drain()} is called
 * in between: it takes what has arrived, writes it to the journal and
 * returns. It waits for nothing. Between two calls the events wait in the
 * pipe, and for no longer than one native request takes.
 *
 * ## It cannot affect the work
 *
 * **No method here raises.** Whatever goes wrong — a subscription refused, a
 * disk that is full, a defect in this class — ends as a reason the collection
 * is incomplete, and the engineering execution proceeds exactly as it would
 * have. The converse is the point of the outcome being separate: nothing that
 * went wrong here is silent either.
 *
 * ## A second subscription recovers nothing
 *
 * A lost subscription is opened again, a bounded number of times, so that what
 * happens afterwards is still seen. The runtime replays nothing, so what
 * happened in between is not. Each subscription is a numbered segment in the
 * journal, and a collection with more than one is incomplete.
 */
class EventCollection
{
    private const RESUBSCRIBE_AFTER_MS = 1000;

    /** How many event identifiers are remembered at most, for recognising a repeat. */
    private const REMEMBERED = 50_000;

    private ?EventJournal $journal = null;

    private ?OpenCodeStream $stream = null;

    private readonly EventSequences $sequences;

    /** @var array<string, true> */
    private array $identities = [];

    /** @var array<string, int> */
    private array $counts = [
        'received' => 0, 'recorded' => 0, 'fragments' => 0, 'heartbeats' => 0, 'unrecognised' => 0,
        'malformed' => 0, 'duplicates' => 0, 'late' => 0, 'subscriptions' => 0, 'disconnections' => 0,
    ];

    /** @var array<string, true> */
    private array $reasons = [];

    /** The current subscription, counted from one. */
    private int $segment = 0;

    /** Whether the runtime has confirmed the current subscription. */
    private bool $confirmed = false;

    private int $subscribedAt = 0;

    private int $oversized = 0;

    /** Whether the server is being stopped deliberately, so that the stream ending is expected. */
    private bool $ending = false;

    /** Whether collection itself failed and has stopped. */
    private bool $failed = false;

    private bool $full = false;

    private bool $released = true;

    private int $resubscriptions;

    private ?CollectionOutcome $outcome = null;

    /**
     * @param  Closure(): OpenCodeStream  $subscribe
     * @param  array<int, string>  $secrets
     */
    public function __construct(
        private readonly string $invocationId,
        private readonly Closure $subscribe,
        private readonly array $secrets = [],
        /** Whether the invocation continues a session whose history precedes it. */
        private readonly bool $continued = false,
    ) {
        $this->sequences = new EventSequences;
        $this->resubscriptions = max(0, (int) config('factory.opencode.collection.resubscriptions'));
    }

    /** Open the journal and the subscription, and wait for the runtime to confirm it. */
    public function begin(): void
    {
        $this->guard(function (): void {
            $this->journal = EventJournal::create($this->invocationId);
            $this->journal->append('opened', [
                'version' => EventJournal::VERSION,
                'invocation' => $this->invocationId,
                'continued_session' => $this->continued,
            ]);

            $this->subscribe();

            while ($this->stream !== null && ! $this->confirmed) {
                $this->take();

                if ($this->stream !== null && ! $this->confirmed) {
                    usleep(20_000);
                }
            }
        });

        if (! $this->confirmed) {
            $this->guard(fn () => $this->incomplete('not_subscribed_before_submission'));
        }
    }

    /** Whether the runtime confirmed a subscription that is still open. */
    public function active(): bool
    {
        return $this->confirmed && $this->stream !== null;
    }

    /** Take whatever has arrived, and return without waiting. */
    public function drain(): void
    {
        if ($this->failed || $this->outcome !== null) {
            return;
        }

        $this->guard(function (): void {
            $this->take();

            if ($this->stream === null
                && ! $this->ending
                && $this->resubscriptions > 0
                && $this->sinceSubscribing() >= self::RESUBSCRIBE_AFTER_MS) {
                $this->resubscriptions--;
                $this->subscribe();
            }
        });
    }

    /**
     * Take what has arrived, and expect the stream to end.
     *
     * Called immediately before the Factory stops a server whose work it has
     * finished supervising. It is the only thing that makes the stream ending
     * unremarkable: at any other moment it is a disconnection.
     */
    public function expectServerStop(): void
    {
        $this->guard($this->take(...));
        $this->ending = true;
    }

    /**
     * Take the last events, release the transport, and close the journal.
     *
     * Bounded, and safe to repeat.
     */
    public function finish(): CollectionOutcome
    {
        if ($this->outcome !== null) {
            return $this->outcome;
        }

        $this->guard(function (): void {
            $until = hrtime(true) + max(0, (int) config('factory.opencode.collection.final_drain')) * 1_000_000;

            $this->take();

            while ($this->stream !== null && hrtime(true) < $until) {
                usleep(20_000);
                $this->take();
            }

            if ($this->stream !== null) {
                // Still open means still able to say something nobody will
                // now hear.
                $this->incomplete('stream_outlived_collection');
            }
        });

        $this->guard($this->release(...));

        $gaps = $this->sequences->gaps();
        $joined = $this->sequences->joined();

        if (array_filter($gaps, fn (array $gap) => ! $gap['unpublished_usage']) !== []) {
            $this->reasons['sequence_gap'] = true;
        }

        if ($joined !== [] && ! $this->continued) {
            $this->reasons['beginning_not_observed'] = true;
        }

        $reasons = array_keys($this->reasons);

        $outcome = fn (array $reasons): CollectionOutcome => new CollectionOutcome(
            state: match (true) {
                $this->counts['subscriptions'] === 0 => CollectionOutcome::UNAVAILABLE,
                $reasons === [] => CollectionOutcome::COMPLETE,
                default => CollectionOutcome::INCOMPLETE,
            },
            reasons: $reasons,
            counts: $this->counts,
            gaps: $gaps,
            journal: $this->journal?->path,
            transportReleased: $this->released,
        );

        $this->outcome = $outcome($reasons);

        try {
            $this->journal?->append('closed', $this->outcome->describe() + [
                'sequences' => (object) $this->sequences->highest(),
                'joined_at' => (object) $joined,
            ]);
            $this->journal?->close();
        } catch (Throwable) {
            // The file will read as never closed, and this has to agree.
            $this->outcome = $outcome(array_values(array_unique([...$reasons, 'event_journal_unusable'])));
        }

        return $this->outcome;
    }

    /*
    |--------------------------------------------------------------------------
    | The subscription
    |--------------------------------------------------------------------------
    */

    private function subscribe(): void
    {
        $this->segment++;
        $this->confirmed = false;
        $this->oversized = 0;
        $this->subscribedAt = hrtime(true);

        try {
            $this->stream = ($this->subscribe)();
        } catch (Throwable $e) {
            if (self::named($e) === 'stale_connection') {
                // The server this was reading from is gone. There is nothing
                // left to subscribe to.
                $this->resubscriptions = 0;
            }

            $this->journal?->append('subscription_failed', ['segment' => $this->segment, 'because' => self::named($e)]);
            $this->incomplete('subscription_failed');
        }
    }

    /** Take every event that has already arrived on the current subscription. */
    private function take(): void
    {
        if ($this->stream === null) {
            return;
        }

        $because = null;

        try {
            $events = $this->stream->poll();
        } catch (OpenCodeException $e) {
            // Silence past the idle timeout: the stream closed itself.
            $events = [];
            $because = self::named($e);
        }

        foreach ($events as $event) {
            $this->consider($event);
        }

        while ($this->oversized < $this->stream->oversized()) {
            $this->oversized++;
            $this->malformed('frame_too_large');
        }

        if ($this->stream->closed()) {
            $this->lost($because ?? 'the stream ended');

            return;
        }

        $timeout = max(1, (int) config('factory.opencode.collection.subscription_timeout')) * 1000;

        if (! $this->confirmed && $this->sinceSubscribing() >= $timeout) {
            $this->lost('the runtime did not confirm the subscription in time');
        }
    }

    /** The current subscription is over, and this says whether that was meant to happen. */
    private function lost(string $because): void
    {
        if ($this->stream?->hasIncompleteFrame() === true) {
            $this->malformed('frame_never_completed');
        }

        $expected = $this->ending && $this->confirmed;

        $record = match (true) {
            $expected => 'ended',
            $this->confirmed => 'disconnected',
            default => 'subscription_failed',
        };

        $this->journal?->append($record, [
            'segment' => $this->segment,
            'because' => $expected ? 'the Factory stopped the server' : $because,
        ]);

        if ($record === 'disconnected') {
            $this->counts['disconnections']++;
        }

        if (! $expected) {
            $this->incomplete($record);
        }

        $this->release();
    }

    /**
     * Terminate the current transport process, on both sides of the container.
     *
     * Even when the stream ended by itself: the host-side client going away
     * says nothing about the one inside the container.
     */
    private function release(): void
    {
        $stream = $this->stream;
        $this->stream = null;
        $this->confirmed = false;

        if ($stream !== null) {
            $this->released = $stream->close()->terminated && $this->released;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The events
    |--------------------------------------------------------------------------
    */

    private function consider(ServerSentEvent $frame): void
    {
        if ($frame->isHeartbeat()) {
            $this->counts['heartbeats']++;

            return;
        }

        $this->counts['received']++;

        $event = NativeEvent::read($frame->data, $this->secrets);

        if (is_string($event)) {
            $this->malformed($event);

            return;
        }

        if ($event->type === NativeEvent::CONNECTED) {
            $this->confirmed = true;
            $this->counts['subscriptions']++;
            $this->journal?->append('subscribed', ['segment' => $this->segment, 'event' => $event->toArray()]);

            return;
        }

        if ($event->isFragment()) {
            // Content, one per token, bounded by durable events of its own.
            // Counted, and visible in the journal as skipped ordinals.
            $this->counts['fragments']++;

            return;
        }

        if ($event->id !== null && isset($this->identities[$event->id])) {
            $this->duplicate('id', $event);

            return;
        }

        if ($event->aggregateId !== null && $event->sequence !== null) {
            $position = $this->sequences->observe($event->aggregateId, $event->sequence, $this->segment);

            if ($position['state'] === 'duplicate') {
                $this->duplicate('sequence', $event);

                return;
            }

            if ($position['state'] === 'late') {
                $this->counts['late']++;
            }

            if ($position['state'] === 'gap') {
                $this->record('gap', [
                    'aggregate' => $event->aggregateId,
                    'from' => $position['from'] ?? null,
                    'to' => $position['to'] ?? null,
                    'disconnected' => $position['disconnected'] ?? false,
                ]);
            }
        }

        if ($event->id !== null) {
            $this->remember($event->id);
        }

        $this->sequences->account($event);

        if (! $event->recognised) {
            $this->counts['unrecognised']++;
        }

        if ($this->record('event', $event->toArray())) {
            $this->counts['recorded']++;
        }
    }

    private function malformed(string $because): void
    {
        $this->counts['malformed']++;
        $this->record('malformed', ['because' => $because]);
        $this->incomplete('malformed_event');
    }

    /** The first is kept, and this says there was a second. */
    private function duplicate(string $identity, NativeEvent $event): void
    {
        $this->counts['duplicates']++;
        $this->record('duplicate', ['identity' => $identity] + array_diff_key(
            $event->toArray(),
            ['fields' => true, 'withheld' => true],
        ));
    }

    private function remember(string $id): void
    {
        if (count($this->identities) >= self::REMEMBERED) {
            $this->identities = array_slice($this->identities, intdiv(self::REMEMBERED, 2), null, true);
        }

        $this->identities[$id] = true;
    }

    /**
     * Append one record about the stream, unless the journal is full.
     *
     * `n` is the event's ordinal among everything received, so what was
     * counted and not recorded is visible as the numbers in between.
     *
     * @param  array<string, mixed>  $fields
     */
    private function record(string $record, array $fields): bool
    {
        if ($this->journal === null || $this->full) {
            return false;
        }

        if ($this->journal->bytes() >= max(1, (int) config('factory.opencode.collection.max_journal_bytes'))) {
            $this->full = true;
            $this->incomplete('journal_full');

            return false;
        }

        $this->journal->append($record, ['n' => $this->counts['received'], 'segment' => $this->segment] + $fields);

        return true;
    }

    /** Record, once each, why this collection will not be complete. */
    private function incomplete(string $reason): void
    {
        if (! isset($this->reasons[$reason])) {
            $this->reasons[$reason] = true;
            $this->journal?->append('incomplete', ['reason' => $reason]);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Containment
    |--------------------------------------------------------------------------
    */

    /**
     * Do one thing, and let nothing out of it.
     *
     * A failure in here is a defect in the evidence, so it is recorded as one
     * and collection stops: the subscription is released, and the work being
     * observed is not told.
     */
    private function guard(Closure $step): void
    {
        try {
            $step();
        } catch (Throwable $e) {
            $this->failed = true;
            $reason = $e instanceof OpenCodeException ? self::named($e) : 'collector_failed';

            try {
                $this->incomplete($reason);
            } catch (Throwable) {
                // The journal is what failed. The outcome still says so.
            }

            try {
                $this->release();
            } catch (Throwable) {
                $this->released = false;
            }
        }
    }

    /** A stable name for a failure, and never its message. */
    private static function named(Throwable $e): string
    {
        return ($e instanceof OpenCodeException ? $e->type : null) ?? class_basename($e);
    }

    private function sinceSubscribing(): int
    {
        return (int) ((hrtime(true) - $this->subscribedAt) / 1_000_000);
    }
}
