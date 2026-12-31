<?php

namespace App\OpenCode;

/**
 * One OpenCode server that has been stopped, and positively established as
 * stopped.
 *
 * A shutdown is only ever recorded from evidence of absence, never from the
 * absence of evidence. There are exactly two things that count as evidence
 * here, and a probe that merely failed is neither of them:
 *
 * - The process directory is gone from the container's "/proc".
 * - The process directory is there and its start time differs from the one
 *   recorded, which means the PID has been recycled and the process that was
 *   owned is gone.
 *
 * On top of that, no process carrying this lifecycle's launch marker may
 * remain. That second sweep is what distinguishes "the PID we signalled is
 * gone" from "the server is gone", and the two came apart in the study's own
 * notes: a background shell tool call may be re-parented to PID 1 and survive.
 *
 * What a shutdown deliberately does *not* do: it does not remove the native
 * session state, the data directory, the configuration, the executable or the
 * container. The study established that sessions live in SQLite and that a
 * subsequent server continues them, which only holds if a stop leaves all of
 * it exactly where it is.
 */
final readonly class ServerShutdown
{
    public function __construct(
        public string $workspaceId,
        public string $containerId,
        /** The process that was owned, whether or not it was still alive. */
        public ?int $pid,
        /** Whether a signal was actually sent. */
        public bool $signalled,
        /** Whether SIGTERM alone was enough. */
        public bool $terminatedGracefully,
        /** Whether SIGKILL was needed to finish it. */
        public bool $forced,
        /** Whether the process was already gone when the shutdown began. */
        public bool $alreadyStopped,
        /** How long termination took, in milliseconds, when a signal was sent. */
        public ?int $elapsedMs,
        /** What was established, in the order it was established. @var array<int, string> */
        public array $verified = [],
    ) {}

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => substr($this->containerId, 0, 12),
            'pid' => $this->pid,
            'signalled' => $this->signalled,
            'graceful' => $this->terminatedGracefully,
            'forced' => $this->forced,
            'already_stopped' => $this->alreadyStopped,
            'elapsed_ms' => $this->elapsedMs,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
