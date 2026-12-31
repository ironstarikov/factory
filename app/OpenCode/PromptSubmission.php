<?php

namespace App\OpenCode;

/**
 * What became of one attempt to submit an engineering prompt.
 *
 * ## Three outcomes, because two would be a lie
 *
 * **accepted** — the server answered the prompt route in the 2xx range and the
 * answer was understood. The runtime has the instruction.
 *
 * **rejected** — nothing is running because of it. Either the Factory refused
 * before anything was sent (an unauthorised selection, a runtime that is not
 * engineering-ready, a session that is not this workspace's, a workspace that
 * already has an invocation), or the server itself answered outside 2xx. In
 * both cases the submission did not happen and may be made again once the
 * cause is addressed.
 *
 * **uncertain** — the request was sent and its fate was not established. A
 * deadline overran, the transport died, the container stopped answering, or a
 * 2xx came back in a shape this does not understand. The prompt may be
 * running, may have been accepted and lost, or may never have arrived.
 *
 * The third state is the one that earns its keep. A transport with no retries
 * — this one, deliberately, because a retried POST against a session API is a
 * duplicated instruction and therefore an engineering agent doing the work
 * twice — has to be able to say "I do not know" rather than fold that case
 * into either of the other two. **Nothing resubmits on an uncertain outcome.**
 * Resolving one means looking at the session, which an operator does with the
 * session's own messages, and 5.1.4d will make durable.
 *
 * ## Acceptance is not completion
 *
 * `POST …/prompt` returns the **user message**, not a result. The feasibility
 * study measured a root session reporting `execution.succeeded` three times
 * over 870 ms with three descendants still running, and acting on the first of
 * those would have truncated the invocation and under-reported its cost by
 * about fifty times. So this object says what was submitted and refuses to
 * imply anything about what was done: `engineeringComplete()` is hard-coded
 * false, because an absent method reads as an oversight and a false one reads
 * as a boundary. Completion detection is a later milestone's and composes
 * several native routes with a settling window.
 */
final readonly class PromptSubmission
{
    /** The server took the prompt. Nothing is implied about the work. */
    public const ACCEPTED = 'accepted';

    /** Nothing is running because of this submission. */
    public const REJECTED = 'rejected';

    /** The request was sent and its fate was not established. */
    public const UNCERTAIN = 'uncertain';

    public function __construct(
        public string $workspaceId,
        public string $outcome,
        /** The selection the prompt was submitted under. */
        public EngineeringSelection $selection,
        /** The native session, when one was created or retrieved before the attempt. */
        public ?string $sessionId = null,
        /** Whether that session already existed, rather than having been created for this prompt. */
        public bool $continued = false,
        /** The native identifier of the message the runtime recorded, when it reported one. */
        public ?string $messageId = null,
        /**
         * The native identifier the Factory asked the runtime to record it under.
         *
         * Minted before anything was sent, which is what makes it useful: a
         * submission that answered nothing still names the message the runtime
         * may be holding, and the session can be read for exactly that id
         * rather than for "something recent that looks like it".
         */
        public ?string $requestedMessageId = null,
        /** Why this was rejected or is uncertain, as one plain sentence. */
        public ?string $reason = null,
        /** The failure type behind it, for a caller that distinguishes machine-readably. */
        public ?string $failure = null,
        /** Whether a request was put on the wire at all. */
        public bool $sent = false,
        /** How long the attempt took end to end, in milliseconds. */
        public int $elapsedMs = 0,
    ) {}

    public function accepted(): bool
    {
        return $this->outcome === self::ACCEPTED;
    }

    public function rejected(): bool
    {
        return $this->outcome === self::REJECTED;
    }

    /** Whether the fate of a request that was sent could not be established. */
    public function uncertain(): bool
    {
        return $this->outcome === self::UNCERTAIN;
    }

    /**
     * Whether the engineering work is finished.
     *
     * Always false, including — especially — when the prompt was accepted.
     * Nothing in this milestone observes completion, and a submission outcome
     * is incapable of reporting one.
     */
    public function engineeringComplete(): bool
    {
        return false;
    }

    /** Whether submitting again is safe, which is only ever true for a refusal. */
    public function safeToSubmitAgain(): bool
    {
        return $this->outcome === self::REJECTED && ! $this->sent;
    }

    /**
     * The same submission, with its fate established after the fact.
     *
     * The one legitimate way an uncertain outcome changes: the session was
     * read for the identifier this submission asked the runtime to record, and
     * the message either was or was not there. Nothing is resubmitted to find
     * that out, and a reading that establishes nothing leaves the uncertainty
     * exactly where it was.
     */
    public function resolvedAs(string $outcome, ?string $messageId, string $reason, ?string $failure = null): self
    {
        return new self(
            workspaceId: $this->workspaceId,
            outcome: $outcome,
            selection: $this->selection,
            sessionId: $this->sessionId,
            continued: $this->continued,
            messageId: $messageId ?? $this->messageId,
            requestedMessageId: $this->requestedMessageId,
            reason: $reason,
            failure: $failure,
            sent: $this->sent,
            elapsedMs: $this->elapsedMs,
        );
    }

    /** What this outcome means, in one sentence an operator can act on. */
    public function summary(): string
    {
        return match ($this->outcome) {
            self::ACCEPTED => sprintf(
                'the runtime accepted the prompt for session %s. That is acceptance and not completion: nothing here '
                    .'establishes that any engineering work has finished, or started.',
                (string) $this->sessionId,
            ),
            self::REJECTED => sprintf(
                'the prompt was not submitted: %s. Nothing is running because of it.',
                (string) $this->reason,
            ),
            default => sprintf(
                'the prompt was sent and its fate could not be established: %s. It was NOT resubmitted, and it must '
                    .'not be: read the session\'s own messages to find out whether the runtime has it.',
                (string) $this->reason,
            ),
        };
    }

    /**
     * What an operator may be shown. The prompt text is never here.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'outcome' => $this->outcome,
            'session_id' => $this->sessionId ?? 'none',
            'continued' => $this->continued,
            'message_id' => $this->messageId ?? 'none reported',
            'requested_message_id' => $this->requestedMessageId ?? 'none submitted',
            'request_sent' => $this->sent,
            'failure' => $this->failure,
            'reason' => $this->reason,
            'elapsed_ms' => $this->elapsedMs,
            'engineering_complete' => false,
            'selection' => $this->selection->describe(),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
