<?php

namespace App\OpenCode;

/**
 * What became of one submitted engineering prompt, as far as **execution** is
 * concerned.
 *
 * ## Six outcomes, because fewer would be a lie
 *
 * **executing** — the runtime is still working. Reported by a single look that
 * deliberately did not wait, and never by a completed observation.
 *
 * **completed** — the submitted prompt executed, and the whole session tree —
 * root and every descendant discovered, recursively — reached a terminal,
 * quiescent state that held across the settling window, with nothing waiting
 * for a human and no failure recorded.
 *
 * **failed** — the same quiescent end, reached with at least one execution
 * failure in the tree. The invocation is over; some of it did not work. The
 * failing sessions and jobs are preserved by their native identifiers, because
 * "a descendant failed" is useless and "`ses_…` failed with outcome `failed`"
 * is actionable.
 *
 * **blocked** — the runtime is waiting for a human: a pending permission
 * request, or a pending form. The study measured the trap this exists for — a
 * session awaiting a permission reports `running` for ever — so an observer
 * that did not distinguish it would burn its whole ceiling and then report a
 * timeout, which is a true statement about the clock and a false one about
 * the work. **Nothing is approved and nothing is answered** to get out of it.
 *
 * **timeout** — the observation ceiling passed with work still running. The
 * ceiling is the Factory's, not the runtime's: the study found no native
 * timeout at all, with a session staying `running` through a 120-second
 * stalled provider call.
 *
 * **uncertain** — execution state could not be established. The transport
 * failed, a native route would not answer, the server stopped answering, or
 * the tree went quiet without any evidence that the submitted prompt had ever
 * executed. This is the outcome that earns its keep, and it has one rule
 * attached to it that the other five do not: **a timeout or a transport
 * failure does not establish that engineering execution has stopped.** The
 * work may still be running inside the container, and anything that acts on
 * one of these two outcomes has to act as though it is.
 *
 * ## Execution is not achievement
 *
 * `complete()` says the runtime finished executing the prompt. It says nothing
 * whatever about whether the engineering objective was met, whether the change
 * is correct, whether the tests pass or whether the agent did what it was
 * asked. `objectiveAchieved()` is hard-coded false for the same reason
 * PromptSubmission::engineeringComplete() is: an absent method reads as an
 * oversight and a false one reads as a boundary. Evaluating an objective is a
 * strategy's responsibility and a later milestone's.
 */
final readonly class ExecutionOutcome
{
    /** The runtime is still working. Only a look that did not wait reports this. */
    public const EXECUTING = 'executing';

    /** The prompt executed and the whole tree reached a quiescent end. */
    public const COMPLETED = 'completed';

    /** The same end, with at least one execution failure in the tree. */
    public const FAILED = 'failed';

    /** The runtime is waiting for a human. Nothing was approved or answered. */
    public const BLOCKED = 'blocked';

    /** The observation ceiling passed with work still running. */
    public const TIMEOUT = 'timeout';

    /** Execution state could not be established. */
    public const UNCERTAIN = 'uncertain';

    public function __construct(
        public string $workspaceId,
        public string $state,
        /** The root session the prompt was submitted to. */
        public string $rootSessionId,
        /** The native identifier of the submitted user message, when one was reported. */
        public ?string $messageId = null,
        /**
         * The runtime's own clock as of the prompt's arrival, when it was
         * established.
         *
         * The boundary between this operation and whatever the session was
         * doing before it, and the one number every "is this descendant mine"
         * question is answered against. Null when no boundary was established,
         * which is exactly the case where nothing may be attributed to this
         * operation at all.
         */
        public ?int $anchor = null,
        /** Every session of the operation's tree, root first. @var array<int, string> */
        public array $sessionIds = [],
        /** The descendants discovered during this operation. @var array<int, string> */
        public array $descendants = [],
        /** Execution failures, by native identifier, as plain sentences. @var array<int, string> */
        public array $failures = [],
        /** What the runtime is waiting for a human to answer. @var array<int, PendingInteraction> */
        public array $blockedOn = [],
        /** Sessions still running when observation ended. @var array<int, string> */
        public array $running = [],
        /** Outstanding jobs when observation ended. @var array<int, NativeJob> */
        public array $jobs = [],
        /** What was observed, in order. @var array<int, ExecutionObservation> */
        public array $observations = [],
        /** Whether evidence was found that the submitted prompt itself executed. */
        public bool $executed = false,
        /** How long the tree was continuously quiet before this was reported, in milliseconds. */
        public int $settledMs = 0,
        /** How long observation took end to end, in milliseconds. */
        public int $elapsedMs = 0,
        /** The failure type behind an uncertain outcome, machine-readably. */
        public ?string $failure = null,
        /** Why this is not a completion, as one plain sentence. */
        public ?string $reason = null,
        /** What the observation could not establish, as plain sentences. @var array<int, string> */
        public array $notes = [],
    ) {}

    /** Whether execution finished, successfully or not. */
    public function complete(): bool
    {
        return $this->state === self::COMPLETED || $this->state === self::FAILED;
    }

    /** Whether execution finished with no failure recorded anywhere in the tree. */
    public function successful(): bool
    {
        return $this->state === self::COMPLETED;
    }

    /** Whether the runtime is waiting for a human. */
    public function blocked(): bool
    {
        return $this->state === self::BLOCKED;
    }

    public function timedOut(): bool
    {
        return $this->state === self::TIMEOUT;
    }

    public function uncertain(): bool
    {
        return $this->state === self::UNCERTAIN;
    }

    public function executing(): bool
    {
        return $this->state === self::EXECUTING;
    }

    /**
     * Whether engineering work may still be running inside the container.
     *
     * True for every outcome that did not observe the tree come to rest. A
     * caller that is about to stop a server, release a workspace, submit
     * another prompt or report a request finished must read this rather than
     * the absence of a completion: neither a ceiling nor a dead transport
     * stops anything, and the study demonstrated that killing a host-side
     * client does not stop in-container work.
     */
    public function mayStillBeRunning(): bool
    {
        return ! $this->complete();
    }

    /**
     * Whether the engineering objective was achieved.
     *
     * Always false. Execution completion is not objective evaluation, nothing
     * in this milestone evaluates an objective, and an outcome object is
     * incapable of reporting one.
     */
    public function objectiveAchieved(): bool
    {
        return false;
    }

    /** How many descendant sessions the operation turned out to have. */
    public function descendantCount(): int
    {
        return count($this->descendants);
    }

    /** What this outcome means, in one sentence an operator can act on. */
    public function summary(): string
    {
        return match ($this->state) {
            self::COMPLETED => sprintf(
                'the prompt executed and the whole session tree (%d session(s), %d descendant(s)) was quiet for %d ms '
                    .'with nothing waiting for a human. That is execution completion and not achievement: whether the '
                    .'engineering objective was met is a question nothing here answers.',
                count($this->sessionIds),
                $this->descendantCount(),
                $this->settledMs,
            ),
            self::FAILED => sprintf(
                'execution finished across %d session(s) with %d failure(s): %s',
                count($this->sessionIds),
                count($this->failures),
                implode('; ', $this->failures),
            ),
            self::BLOCKED => sprintf(
                'the runtime is not working, it is waiting for a human: %s. Nothing was approved and nothing was '
                    .'answered. Engineering execution has NOT finished.',
                implode('; ', array_map(fn (PendingInteraction $p) => $p->summary(), $this->blockedOn)),
            ),
            self::TIMEOUT => sprintf(
                'the observation ceiling passed after %d ms with work still running (%s). The ceiling is the '
                    .'Factory\'s own — the runtime has none — and reaching it stops the observation, NOT the '
                    .'engineering work, which may still be running inside the container.',
                $this->elapsedMs,
                $this->running === [] ? sprintf('%d outstanding job(s)', count($this->jobs)) : implode(', ', $this->running),
            ),
            self::EXECUTING => sprintf(
                'the runtime is still working on session %s, as one look that deliberately did not wait reports it. '
                    .'A single quiet instant is not completion and is not reported as one.',
                $this->rootSessionId,
            ),
            default => sprintf(
                'execution state could not be established: %s. This does NOT establish that engineering execution has '
                    .'stopped — the work may still be running inside the container — and nothing was retried.',
                rtrim((string) $this->reason, '. '),
            ),
        };
    }

    /**
     * What an operator may be shown. No prompt text and no message content.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'state' => $this->state,
            'root_session_id' => $this->rootSessionId,
            'message_id' => $this->messageId ?? 'none reported',
            'anchor' => $this->anchor ?? 'not established',
            'sessions' => count($this->sessionIds),
            'descendants' => $this->descendants === [] ? 'none' : implode(', ', $this->descendants),
            'prompt_executed' => $this->executed,
            'failures' => $this->failures,
            'blocked_on' => array_map(fn (PendingInteraction $p) => $p->describe(), $this->blockedOn),
            'running' => $this->running,
            'outstanding_jobs' => array_map(fn (NativeJob $job) => $job->describe(), $this->jobs),
            'observations' => count($this->observations),
            'settled_ms' => $this->settledMs,
            'elapsed_ms' => $this->elapsedMs,
            'failure' => $this->failure,
            'reason' => $this->reason,
            'notes' => $this->notes,
            'may_still_be_running' => $this->mayStillBeRunning(),
            'objective_achieved' => false,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
