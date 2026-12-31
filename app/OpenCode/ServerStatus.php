<?php

namespace App\OpenCode;

/**
 * What one workspace's OpenCode server lifecycle is, as established by looking
 * at it.
 *
 * Read-only in the strict sense: producing one of these starts nothing, stops
 * nothing, signals nothing, repairs nothing and reclaims nothing. It is the
 * mechanism by which an **interrupted** lifecycle is detected without
 * introducing recovery — there is no scheduled scanner, no reconciliation job
 * and no redispatch anywhere in this milestone, so the only thing that ever
 * looks is an operator or the next deliberate start.
 *
 * The five states are chosen so that "not running" is never a single answer,
 * because the differences between them are the whole point:
 *
 * - **absent** — no ownership record. Nothing was started from here.
 * - **running** — a recorded process that is there, is the pinned executable,
 *   runs as the development user, carries this lifecycle's launch marker, and
 *   has the recorded start time. Four facts, not one.
 * - **interrupted** — the Factory was killed between launching a server and
 *   recording its process identity, *or* a recorded process is gone and the
 *   record was never resolved. Either way a start is refused; nothing here
 *   decides which is the tidier story.
 * - **orphaned** — a running server whose owning Factory process is gone.
 * - **uncertain** — the container could not answer, the process table could not
 *   be read, or what is at the recorded PID is not what was started. Uncertain
 *   is the most important state in the set: it is the one that must not be
 *   rounded down to "stopped", because rounding it down is how a second server
 *   gets started over a live one.
 */
final readonly class ServerStatus
{
    public const ABSENT = 'absent';

    public const RUNNING = 'running';

    public const INTERRUPTED = 'interrupted';

    public const ORPHANED = 'orphaned';

    public const UNCERTAIN = 'uncertain';

    public function __construct(
        public string $workspaceId,
        public string $state,
        /** The claim this was read from, when there is one. */
        public ?ServerOwnership $ownership = null,
        /** Plain sentences describing what was established, in order. @var array<int, string> */
        public array $findings = [],
        /**
         * Process ids in the container carrying this lifecycle's launch
         * marker, when a sweep was made.
         *
         * Only ever populated for a record whose own PID is unknown or no
         * longer matches. It is reported so that a human can act on it; the
         * Factory itself only ever acts on one of these after confirming the
         * same four identity facts a recorded PID has to satisfy.
         *
         * @var array<int, int>
         */
        public array $markedProcesses = [],
    ) {}

    /** Whether a new server may be started over this. */
    public function permitsStart(): bool
    {
        return $this->state === self::ABSENT;
    }

    /** Whether this describes a server the Factory can positively identify and signal. */
    public function isRunning(): bool
    {
        return $this->state === self::RUNNING || $this->state === self::ORPHANED;
    }

    /**
     * Why a start is being refused, as one sentence, or null when it is not.
     */
    public function refusal(): ?string
    {
        return match ($this->state) {
            self::ABSENT => null,
            self::RUNNING => sprintf(
                'process %d in container %s has been running since %s',
                (int) $this->ownership?->pid,
                (string) $this->ownership?->shortContainerId(),
                (string) $this->ownership?->startedAt,
            ),
            self::ORPHANED => sprintf(
                'process %d in container %s is running and the Factory process %d that started it is gone',
                (int) $this->ownership?->pid,
                (string) $this->ownership?->shortContainerId(),
                (int) ($this->ownership?->owner['pid'] ?? 0),
            ),
            self::INTERRUPTED => $this->markedProcesses === []
                ? 'a launch was recorded and no process carrying its marker could be found, so what that launch '
                    .'produced is not established'
                : sprintf(
                    'a launch was recorded without a process identity and %d process(es) carrying its marker are '
                        .'still running: %s',
                    count($this->markedProcesses),
                    implode(', ', $this->markedProcesses),
                ),
            default => 'the state of the recorded server could not be established',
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
            'workspace_id' => $this->workspaceId,
            'state' => $this->state,
            'record' => $this->ownership?->toArray(),
            'marked_processes' => $this->markedProcesses,
            'findings' => $this->findings,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
