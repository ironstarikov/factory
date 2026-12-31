<?php

namespace App\OpenCode;

/**
 * What became of an attempt to stop engineering work that was running.
 *
 * ## Four outcomes, and the distinction between three of them is the milestone
 *
 * **quiet** — there was nothing to interrupt. The tree had nothing running, no
 * outstanding job and nothing waiting for a human when interruption began, and
 * that was established by observation rather than assumed. Nothing was
 * signalled and no session was asked to stop.
 *
 * **interrupted** — *confirmed native interruption*. Every session of the
 * tree, descendants before their parents, was asked to stop; the tree was then
 * observed quiet across a settling window; the server is still running and
 * every session, message, cost and outcome the runtime recorded is intact.
 * This is the good end, and it is the only one that preserves the ability to
 * read what the invocation did from the runtime itself.
 *
 * **terminated** — *confirmed server termination*. Native interruption did not
 * establish that execution stopped, so the server process was terminated
 * inside the container and its death verified there — the existing,
 * already-proven capability, not a new one. The sessions survive in SQLite and
 * a later server in the same workspace can read them; what does not survive is
 * the running work, which was the point.
 *
 * **uncertain** — nothing established that execution stopped. The transport
 * died, the routes would not answer, the deadline passed, or termination
 * itself could not be confirmed. **This is not a failure to report; it is a
 * state to contain.** An uncertain outcome means an engineering agent may
 * still be editing a checkout, and the Factory's answer is to hold the
 * workspace against further execution until a human resolves it, leaving the
 * container and everything in it exactly as it is.
 *
 * ## Confirmed stopping is not confirmed containment
 *
 * These are separate properties and the type keeps them separate. `stopped()`
 * says execution was established stopped. `contained()` says nothing started
 * by that execution is known to have survived it — and it can be false while
 * `stopped()` is true, because the study was explicit that it never measured a
 * `background: true` shell call or a persistent PTY against server
 * termination, and both plausibly re-parent to init and live on.
 *
 * So `residual` carries the processes the container's init adopted while the
 * Factory was stopping things, and an outcome that has any is an outcome that
 * will not claim containment, whatever else it established. **Stopping
 * OpenCode is not the same as terminating every process OpenCode started**,
 * and nothing here says otherwise.
 */
final readonly class InterruptionOutcome
{
    /** There was nothing running to interrupt, and that was observed. */
    public const QUIET = 'quiet';

    /** Native interruption was confirmed to have stopped execution. */
    public const INTERRUPTED = 'interrupted';

    /** Native interruption was insufficient; the server was verifiably terminated. */
    public const TERMINATED = 'terminated';

    /** Nothing established that engineering execution has stopped. */
    public const UNCERTAIN = 'uncertain';

    public function __construct(
        public string $workspaceId,
        public string $state,
        /** The root session of the operation that was interrupted. */
        public string $rootSessionId,
        /** Every session of its tree, root first. @var array<int, string> */
        public array $sessionIds = [],
        /** Descendants discovered while interrupting, which had never been told to stop before. @var array<int, string> */
        public array $discovered = [],
        /** Every interruption request made, in the order it was made. @var array<int, SessionInterrupt> */
        public array $interrupts = [],
        /** What was observed, in order. @var array<int, ExecutionObservation> */
        public array $observations = [],
        /** What the runtime was waiting for a human to answer, preserved and never answered. @var array<int, PendingInteraction> */
        public array $blockedOn = [],
        /** Sessions still reported running when this ended. @var array<int, string> */
        public array $running = [],
        /** Jobs still outstanding when this ended. @var array<int, NativeJob> */
        public array $jobs = [],
        /** The verified server termination, when it came to that. */
        public ?ServerShutdown $shutdown = null,
        /** Processes init adopted while the Factory was stopping things. @var array<int, int> */
        public array $residual = [],
        /** Whether any residual process is the pinned runtime itself. */
        public bool $residualRuntime = false,
        /** How many rounds of interrupting the whole tree were made. */
        public int $rounds = 0,
        /** How long the tree was continuously quiet before this was reported, in milliseconds. */
        public int $settledMs = 0,
        /** How long the whole interruption took, in milliseconds. */
        public int $elapsedMs = 0,
        /** The failure type behind an uncertain outcome, machine-readably. */
        public ?string $failure = null,
        /** Why this is what it is, as one plain sentence. */
        public ?string $reason = null,
        /** What could not be established, as plain sentences. @var array<int, string> */
        public array $notes = [],
        /** The hold placed on this workspace, when containment was not established. */
        public ?ExecutionHold $hold = null,
    ) {}

    /** Whether engineering execution was established stopped, by any means. */
    public function stopped(): bool
    {
        return in_array($this->state, [self::QUIET, self::INTERRUPTED, self::TERMINATED], true);
    }

    /** Whether the runtime's own interruption was enough, with the server left running. */
    public function confirmedNative(): bool
    {
        return $this->state === self::INTERRUPTED || $this->state === self::QUIET;
    }

    /** Whether it took terminating the server process, verified inside the container. */
    public function confirmedTermination(): bool
    {
        return $this->state === self::TERMINATED;
    }

    public function uncertain(): bool
    {
        return $this->state === self::UNCERTAIN;
    }

    /**
     * Whether engineering work may still be running inside the container.
     *
     * True for an uncertain outcome, and true for a confirmed stop that left
     * processes behind. A caller about to release a workspace, report a
     * request finished or start another invocation reads this.
     */
    public function mayStillBeRunning(): bool
    {
        return ! $this->stopped() || $this->residual !== [];
    }

    /**
     * Whether nothing started by this execution is known to have survived it.
     *
     * Never a proof. It is the absence of adopted processes plus a probe that
     * actually ran, and the study explicitly did not test a background shell
     * call or a persistent PTY against server termination.
     */
    public function contained(): bool
    {
        return $this->stopped() && $this->residual === [];
    }

    /** Whether this workspace now needs a human before anything else runs in it. */
    public function requiresAdministrativeResolution(): bool
    {
        return $this->hold !== null;
    }

    /** Whether anything was asked to stop at all. */
    public function asked(): bool
    {
        return $this->interrupts !== [];
    }

    /** The sessions the runtime accepted an interruption for. @return array<int, string> */
    public function acceptedSessions(): array
    {
        return array_values(array_unique(array_map(
            fn (SessionInterrupt $interrupt) => $interrupt->sessionId,
            array_filter($this->interrupts, fn (SessionInterrupt $i) => $i->accepted),
        )));
    }

    /** What this outcome means, in one sentence an operator can act on. */
    public function summary(): string
    {
        return match ($this->state) {
            self::QUIET => sprintf(
                'there was nothing to interrupt: the tree of %d session(s) had nothing running, no outstanding job '
                    .'and nothing waiting for a human when interruption began. Nothing was asked to stop and no '
                    .'process was signalled.%s',
                count($this->sessionIds),
                $this->residualNote(),
            ),
            self::INTERRUPTED => sprintf(
                'engineering execution was confirmed stopped by native interruption: %d session(s) were asked to '
                    .'stop, descendants before their parents, over %d round(s), and the whole tree was then quiet '
                    .'for %d ms. The server is still running and every native session, message and outcome is '
                    .'intact.%s',
                count($this->acceptedSessions()),
                $this->rounds,
                $this->settledMs,
                $this->residualNote(),
            ),
            self::TERMINATED => sprintf(
                'native interruption did not establish that execution had stopped (%s), so the server process was '
                    .'terminated inside the container and its death verified there. The native sessions survive in '
                    .'the runtime\'s own database; the work does not.%s',
                rtrim((string) $this->reason, '. '),
                $this->residualNote(),
            ),
            default => sprintf(
                'engineering execution was NOT established stopped: %s. Work may still be running inside the '
                    .'container, changing the checkout. Nothing was removed, nothing was retried, and this workspace '
                    .'is held against further engineering execution until an administrator resolves it.%s',
                rtrim((string) $this->reason, '. '),
                $this->residualNote(),
            ),
        };
    }

    /** What the probe found had outlived the stopping, said plainly or not at all. */
    private function residualNote(): string
    {
        if ($this->residual === []) {
            return '';
        }

        return sprintf(
            ' Process(es) %s in the container were adopted by init while this was happening and are unaccounted for%s'
                .' — stopping OpenCode is not the same as terminating every process OpenCode started, and this does '
                .'not claim otherwise.',
            implode(', ', $this->residual),
            $this->residualRuntime ? ', one of them running the pinned executable itself' : '',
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
            'state' => $this->state,
            'root_session_id' => $this->rootSessionId,
            'sessions' => $this->sessionIds,
            'discovered_while_interrupting' => $this->discovered === [] ? 'none' : implode(', ', $this->discovered),
            'interrupts' => array_map(fn (SessionInterrupt $i) => $i->describe(), $this->interrupts),
            'rounds' => $this->rounds,
            'blocked_on' => array_map(fn (PendingInteraction $p) => $p->describe(), $this->blockedOn),
            'still_running' => $this->running,
            'outstanding_jobs' => array_map(fn (NativeJob $job) => $job->describe(), $this->jobs),
            'server_shutdown' => $this->shutdown?->describe(),
            'residual_processes' => $this->residual === [] ? 'none observed' : implode(', ', $this->residual),
            'observations' => count($this->observations),
            'settled_ms' => $this->settledMs,
            'elapsed_ms' => $this->elapsedMs,
            'failure' => $this->failure,
            'reason' => $this->reason,
            'notes' => $this->notes,
            'confirmed_native_interruption' => $this->confirmedNative(),
            'confirmed_server_termination' => $this->confirmedTermination(),
            'may_still_be_running' => $this->mayStillBeRunning(),
            'contained' => $this->contained(),
            'requires_administrative_resolution' => $this->requiresAdministrativeResolution(),
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
