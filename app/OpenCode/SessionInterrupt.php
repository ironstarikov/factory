<?php

namespace App\OpenCode;

/**
 * One session that was asked to stop, and what the runtime said about it.
 *
 * Deliberately three separate facts rather than one boolean, because the three
 * come apart and a caller that conflated them would overstate what it knows:
 *
 * - **asked** — a request was made for this session at all. A session
 *   discovered after the round that interrupted its parent has not been.
 * - **accepted** — the runtime answered the route successfully.
 * - **acknowledged** — the answer actually said `{"interrupted":true}`.
 *
 * And none of the three is *stopped*. The study measured a root answering
 * `interrupted: true` while its descendant went on running with its background
 * job outstanding; whether execution stopped is established afterwards, from
 * the activity routes, by ExecutionInterruption.
 *
 * A session that could not be interrupted carries the refusal as a plain
 * sentence and is counted against confirmation. It is never retried in a loop
 * of its own: the next round interrupts the whole tree again, which is the
 * same request made in the same order with the tree re-read in between.
 */
final readonly class SessionInterrupt
{
    public function __construct(
        /** The session this concerns. */
        public string $sessionId,
        /** Whether the runtime answered the interrupt route successfully. */
        public bool $accepted,
        /** Whether the answer said `interrupted: true`. */
        public bool $acknowledged = false,
        /** How long the request took, in milliseconds. */
        public int $elapsedMs = 0,
        /** Why the runtime would not take it, when it would not. */
        public ?string $refusal = null,
        /** The failure type behind a refusal, machine-readably. */
        public ?string $failure = null,
        /** Anything about the answer that is worth saying and is not a refusal. */
        public ?string $note = null,
        /** How deep below the root this session sat when it was interrupted. */
        public int $depth = 0,
    ) {}

    /** One session the runtime would not take an interruption for. */
    public static function refused(string $sessionId, string $because, ?string $failure, int $depth = 0): self
    {
        return new self(
            sessionId: $sessionId,
            accepted: false,
            refusal: $because,
            failure: $failure,
            depth: $depth,
        );
    }

    /** The same interrupt, recorded at a known depth in the tree. */
    public function atDepth(int $depth): self
    {
        return new self(
            sessionId: $this->sessionId,
            accepted: $this->accepted,
            acknowledged: $this->acknowledged,
            elapsedMs: $this->elapsedMs,
            refusal: $this->refusal,
            failure: $this->failure,
            note: $this->note,
            depth: $depth,
        );
    }

    /** One sentence naming what happened to this request. */
    public function summary(): string
    {
        return match (true) {
            ! $this->accepted => sprintf('session %s was not interrupted: %s', $this->sessionId, (string) $this->refusal),
            $this->acknowledged => sprintf(
                'session %s accepted the interruption, which is acceptance and not termination',
                $this->sessionId,
            ),
            default => sprintf(
                'session %s answered the interrupt route successfully without confirming it interrupted anything',
                $this->sessionId,
            ),
        };
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'session_id' => $this->sessionId,
            'depth' => $this->depth,
            'accepted' => $this->accepted,
            'acknowledged' => $this->acknowledged,
            'elapsed_ms' => $this->elapsedMs,
            'refusal' => $this->refusal ?? 'none',
            'note' => $this->note ?? 'none',
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
