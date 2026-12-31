<?php

namespace App\OpenCode;

/**
 * One engineering execution watched to a deadline, and whatever had to be done
 * about it.
 *
 * **Two outcomes, kept apart on purpose.** `execution` is what the runtime did
 * with the prompt. `interruption` is what the Factory then did to the runtime.
 * They are produced by different components against different native routes,
 * they can disagree, and folding them into one verdict would lose the only
 * distinction that matters afterwards: a run that finished on its own and a
 * run that was stopped are not the same event, however similar the file system
 * looks.
 *
 * ## Interrupted work is never successful work
 *
 * `successful()` requires the execution to have completed with no failure
 * **and** nothing to have been interrupted. A timeout that was then cleanly
 * interrupted is a confirmed stop of unfinished work, which is a good outcome
 * for the container and not a good outcome for the task.
 *
 * The converse also holds and is the subtler half: an execution that completed
 * perfectly can still leave `mayStillBeRunning()` true, because an
 * interruption that could not establish containment has the final word on
 * what the container is doing.
 *
 * ## Nothing is retried
 *
 * No resumption, no redispatch, no second prompt, no recovery. Interrupted
 * engineering work is reported as interrupted and left alone — a retried
 * instruction is an agent doing the work twice, with real file changes and
 * real tool calls that no retry can take back.
 */
final readonly class SupervisedExecution
{
    public function __construct(
        public string $workspaceId,
        /** What the runtime did with the prompt. Never rewritten by what followed. */
        public ExecutionOutcome $execution,
        /** What the Factory then did about it, when anything had to be done. */
        public ?InterruptionOutcome $interruption = null,
        /** The deadline this execution was given, in milliseconds. */
        public int $deadlineMs = 0,
        /** How long supervision took end to end, in milliseconds. */
        public int $elapsedMs = 0,
        /** Why interruption was begun, when it was. */
        public ?string $interruptedBecause = null,
        /** What supervision itself could not establish. @var array<int, string> */
        public array $notes = [],
    ) {}

    /** Whether anything was interrupted at all. */
    public function interrupted(): bool
    {
        return $this->interruption !== null;
    }

    /**
     * Whether the engineering prompt executed to completion with no failure
     * and nothing had to be stopped.
     *
     * Still not achievement. Whether the objective was met is a question
     * nothing here answers.
     */
    public function successful(): bool
    {
        return $this->execution->successful() && ! $this->interrupted();
    }

    /** Whether the execution deadline is what ended this. */
    public function deadlineExpired(): bool
    {
        return $this->execution->timedOut();
    }

    /**
     * Whether engineering work may still be running inside the container.
     *
     * The interruption has the last word where there was one: the execution
     * outcome describes what was observed of the work, and the interruption
     * describes what was then established about the runtime that was doing it.
     */
    public function mayStillBeRunning(): bool
    {
        return $this->interruption?->mayStillBeRunning() ?? $this->execution->mayStillBeRunning();
    }

    /** Whether this workspace now needs a human before anything else runs in it. */
    public function requiresAdministrativeResolution(): bool
    {
        return $this->interruption?->requiresAdministrativeResolution() ?? false;
    }

    /** The hold placed on the workspace, when one was. */
    public function hold(): ?ExecutionHold
    {
        return $this->interruption?->hold;
    }

    /** Both claims, in one sentence each, in the order they happened. */
    public function summary(): string
    {
        if (! $this->interrupted()) {
            return sprintf('Execution: %s', $this->execution->summary());
        }

        return sprintf(
            "Execution: %s\nInterruption (%s): %s",
            $this->execution->summary(),
            rtrim((string) $this->interruptedBecause, '. '),
            (string) $this->interruption?->summary(),
        );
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
            'deadline_ms' => $this->deadlineMs,
            'elapsed_ms' => $this->elapsedMs,
            'execution_state' => $this->execution->state,
            'interruption_state' => $this->interruption?->state ?? 'nothing was interrupted',
            'interrupted_because' => $this->interruptedBecause ?? 'nothing had to be interrupted',
            'successful' => $this->successful(),
            'may_still_be_running' => $this->mayStillBeRunning(),
            'requires_administrative_resolution' => $this->requiresAdministrativeResolution(),
            'objective_achieved' => false,
            'notes' => $this->notes,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
