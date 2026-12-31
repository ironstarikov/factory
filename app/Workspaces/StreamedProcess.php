<?php

namespace App\Workspaces;

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Process\PendingProcess;
use LogicException;

/**
 * A running subprocess whose output is handed over once and then forgotten.
 *
 * The ordinary process handle retains everything a subprocess ever printed,
 * in a buffer that moves to a file in the system temporary directory once it
 * passes a megabyte. For a command that answers and exits that is harmless.
 * For an engineering event stream it is wrong twice over: an hour of model
 * output accumulates for nobody, and the file it accumulates in holds
 * prompts, reasoning and tool output verbatim — and is left behind if the
 * Factory is killed, which was measured.
 *
 * So output is not retained at all. Reading takes whatever has arrived since
 * the last read, and what was taken exists only where the reader put it.
 * Standard error is discarded: nothing reads a stream client's prose.
 */
final class StreamedProcess implements InvokedProcess
{
    private readonly InvokedProcess $process;

    /** Bytes that have arrived and not been read. */
    private string $unread = '';

    /** @param  array<int, string>  $command */
    public function __construct(PendingProcess $pending, array $command)
    {
        $this->process = $pending->quietly()->start($command, function (string $type, string $bytes): void {
            if ($type === 'out') {
                $this->unread .= $bytes;
            }
        });
    }

    /** Everything that has arrived since the last read, without waiting for more. */
    public function latestOutput(): string
    {
        // Asking whether it runs is what moves bytes off the pipe.
        $this->process->running();

        $bytes = $this->unread;
        $this->unread = '';

        return $bytes;
    }

    public function id(): ?int
    {
        return $this->process->id();
    }

    public function command(): string
    {
        return $this->process->command();
    }

    public function signal(int $signal): self
    {
        $this->process->signal($signal);

        return $this;
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        return $this->process->stop($timeout, $signal);
    }

    public function running(): bool
    {
        return $this->process->running();
    }

    public function output(): string
    {
        throw new LogicException('A streamed process does not retain its output; read it as it arrives.');
    }

    public function errorOutput(): string
    {
        return '';
    }

    public function latestErrorOutput(): string
    {
        return '';
    }

    public function wait(?callable $output = null): mixed
    {
        throw new LogicException('A streamed process is read, not waited for.');
    }

    public function waitUntil(?callable $output = null): mixed
    {
        throw new LogicException('A streamed process is read, not waited for.');
    }
}
