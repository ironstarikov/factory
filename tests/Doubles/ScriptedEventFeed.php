<?php

namespace Tests\Doubles;

use Closure;
use Illuminate\Contracts\Process\InvokedProcess;

/**
 * A live event subscription a test can add to, cut, or end while the Factory
 * is reading it.
 *
 * ScriptedTransportProcess answers a fixed list of reads, which is the right
 * shape for framing and the wrong one here: what matters about collection is
 * what arrives *during* something else — after a prompt, between two polls,
 * while a server is being stopped.
 */
class ScriptedEventFeed implements InvokedProcess
{
    private string $pending = '';

    private bool $open = true;

    /** @param  (Closure(): bool)|null  $serverAlive  Whether the server this reads from is still there. */
    public function __construct(private readonly ?Closure $serverAlive = null) {}

    /** Emit exactly these bytes. */
    public function push(string $bytes): self
    {
        $this->pending .= $bytes;

        return $this;
    }

    /** Emit one complete event frame. */
    public function event(array $event): self
    {
        return $this->push('data: '.json_encode($event)."\n\n");
    }

    /** Emit one durable session event. */
    public function durable(string $type, string $session, int $sequence, array $data = [], ?string $id = null): self
    {
        return $this->event([
            'id' => $id ?? 'evt_'.substr(sha1($type.$session.$sequence), 0, 24),
            'created' => 1760000000000 + $sequence,
            'type' => $type,
            'data' => ['sessionID' => $session] + $data,
            'durable' => ['aggregateID' => $session, 'seq' => $sequence, 'version' => 1],
        ]);
    }

    /** What the runtime sends first on every subscription. */
    public function connected(): self
    {
        return $this->event([
            'id' => 'evt_connected'.spl_object_id($this),
            'type' => 'server.connected',
            'data' => ['stream' => 'a276a908-8d6a-4e59-bf89-6d9f0c86b5fc'],
        ]);
    }

    /** End the stream from the far side, once what is pending has been read. */
    public function end(): self
    {
        $this->open = false;

        return $this;
    }

    public function latestOutput(): string
    {
        $bytes = $this->pending;
        $this->pending = '';

        return $bytes;
    }

    public function running(): bool
    {
        return $this->pending !== '' || ($this->open && ($this->serverAlive === null || ($this->serverAlive)()));
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        $this->open = false;

        return 0;
    }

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
        return $this;
    }

    public function output(): string
    {
        return '';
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
        return null;
    }

    public function waitUntil(?callable $output = null): mixed
    {
        return null;
    }
}
