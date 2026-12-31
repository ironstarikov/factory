<?php

namespace App\OpenCode;

/**
 * One composite look at what a runtime is still doing for one engineering
 * operation.
 *
 * Four native signals read together and scoped to one session tree: which of
 * the tree's sessions the runtime reports running, which background jobs it is
 * still carrying for them, what it is waiting for a human to answer, and which
 * descendants it has told us about since the last look.
 *
 * ## Why a snapshot is a type and not a tuple
 *
 * Because the thing that goes wrong with completion detection is reading one
 * signal and calling it an answer. The study measured each of them lying on
 * its own: `POST …/prompt` returning means acceptance only; a final assistant
 * text means one turn produced text; `session.execution.succeeded` fires
 * repeatedly and fired three times in 870 ms while three descendants worked;
 * the per-session `wait` route returns while descendants run; and a session
 * blocked on a permission request reports `running` for ever. Giving the
 * composite a name makes "all of these, at one instant" the unit the rest of
 * the algorithm reasons about, and makes a single-signal shortcut something
 * you would have to write deliberately.
 *
 * ## Quiet is not complete
 *
 * `quiet()` says the tree had nothing running and nothing outstanding **at
 * this instant**. That is not completion and this object never claims it is:
 * the root restarts after each background result, so the study's own rule is
 * that quiet has to hold across a settling window of several consecutive
 * observations before it means anything. One quiet observation is one instant
 * between two pieces of work, and ExecutionCompletion is what knows the
 * difference.
 *
 * An observation is also a statement about **what was asked**, not only about
 * what came back: `formsUnobserved` names the sessions whose pending forms the
 * runtime would not report, and a tree with an unobserved session is a tree
 * whose quiet is incomplete evidence.
 */
final readonly class ExecutionObservation
{
    public function __construct(
        /** How long after the observation began this was taken, in milliseconds. */
        public int $atMs,
        /** Every session in the operation's tree as it is known after this look. @var array<int, string> */
        public array $sessionIds,
        /** Sessions of the tree the runtime reports running right now. @var array<int, string> */
        public array $running,
        /** Outstanding background jobs belonging to the tree. @var array<int, NativeJob> */
        public array $jobs,
        /** What the tree is waiting for a human to answer. @var array<int, PendingInteraction> */
        public array $blockedOn,
        /** Sessions discovered for the first time in this look. @var array<int, string> */
        public array $discovered = [],
        /** Sessions whose pending forms this runtime would not report. @var array<int, string> */
        public array $formsUnobserved = [],
    ) {}

    /**
     * Whether the tree had nothing running and nothing outstanding at this
     * instant.
     *
     * Pending interactions are deliberately **not** part of this. A session
     * waiting for a permission is not quiet and is not working either; it is
     * blocked, which is an outcome of its own and is decided before quiet is
     * ever asked about.
     */
    public function quiet(): bool
    {
        return $this->running === [] && $this->jobs === [];
    }

    /** Whether something is waiting for a human. */
    public function blocked(): bool
    {
        return $this->blockedOn !== [];
    }

    /** Whether this look learned of a session the previous ones had not. */
    public function expanded(): bool
    {
        return $this->discovered !== [];
    }

    /** Whether everything this observation needed to ask was answered. */
    public function whole(): bool
    {
        return $this->formsUnobserved === [];
    }

    /** One line naming what the runtime was doing. */
    public function summary(): string
    {
        if ($this->blocked()) {
            return sprintf('waiting for a human: %s', implode('; ', array_map(
                fn (PendingInteraction $pending) => $pending->summary(),
                $this->blockedOn,
            )));
        }

        if ($this->quiet()) {
            return sprintf(
                'nothing running and no outstanding jobs across %d session(s)',
                count($this->sessionIds),
            );
        }

        return sprintf(
            '%d session(s) running (%s) and %d outstanding job(s)',
            count($this->running),
            $this->running === [] ? 'none' : implode(', ', $this->running),
            count($this->jobs),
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
            'at_ms' => $this->atMs,
            'sessions' => $this->sessionIds,
            'running' => $this->running,
            'jobs' => array_map(fn (NativeJob $job) => $job->describe(), $this->jobs),
            'blocked_on' => array_map(fn (PendingInteraction $pending) => $pending->describe(), $this->blockedOn),
            'discovered' => $this->discovered,
            'forms_unobserved' => $this->formsUnobserved,
            'quiet' => $this->quiet(),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
