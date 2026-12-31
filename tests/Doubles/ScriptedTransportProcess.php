<?php

namespace Tests\Doubles;

use Illuminate\Contracts\Process\InvokedProcess;

/**
 * A host-side transport client whose output arrives in exactly the chunks a
 * test says it does.
 *
 * Laravel's own process fake normalises every scripted chunk to one trailing
 * newline, which makes it useless for the question that matters most about an
 * SSE transport: what happens when a read returns half a field, or a frame
 * split three ways, or two frames in one buffer. Those are the ordinary cases
 * on a real socket, so they are scripted literally here — byte for byte,
 * including chunks that end mid-line.
 *
 * It also records the signals it received, which is how "closing a stream
 * stops its host-side client" stops being a hope.
 */
class ScriptedTransportProcess implements InvokedProcess
{
    private int $next = 0;

    private bool $stopped = false;

    /** @var array<int, int> */
    public array $signals = [];

    /**
     * @param  array<int, string>  $chunks  Exactly the bytes each read returns.
     * @param  int  $idlePolls  How many empty reads to answer before ending, after the chunks.
     */
    public function __construct(
        private readonly array $chunks,
        private int $idlePolls = 0,
        private readonly int $exitCode = 0,
        private readonly string $errorOutput = '',
    ) {}

    public function id(): int
    {
        return 4321;
    }

    public function command(): string
    {
        return 'docker exec … opencode api --server … GET /api/event';
    }

    public function signal(int $signal): self
    {
        $this->signals[] = $signal;

        return $this;
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        $this->stopped = true;

        if ($signal !== null) {
            $this->signals[] = $signal;
        }

        return $this->exitCode;
    }

    public function running(): bool
    {
        if ($this->stopped) {
            return false;
        }

        if ($this->next < count($this->chunks)) {
            return true;
        }

        if ($this->idlePolls > 0) {
            $this->idlePolls--;

            return true;
        }

        return false;
    }

    public function output(): string
    {
        return implode('', $this->chunks);
    }

    public function errorOutput(): string
    {
        return $this->errorOutput;
    }

    public function latestOutput(): string
    {
        if ($this->stopped || $this->next >= count($this->chunks)) {
            return '';
        }

        return $this->chunks[$this->next++];
    }

    public function latestErrorOutput(): string
    {
        return '';
    }

    public function wait(?callable $output = null): mixed
    {
        return null;
    }

    public function waitUntil(?callable $output = null): mixed
    {
        return null;
    }
}
