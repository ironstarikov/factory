<?php

namespace App\OpenCode;

/**
 * What closing one stream actually did.
 *
 * Reported rather than assumed, for the same reason a shutdown is: the host
 * side of a stream and the container side are two processes, and only one of
 * them is reachable from the host. "The handle is gone" is not "the client is
 * gone", and a closure that could not establish the second says so.
 *
 * It deliberately carries no claim about the server, the session or any
 * engineering work. Closing a subscription is a statement about a
 * subscription.
 */
final readonly class StreamClosure
{
    public function __construct(
        public string $path,
        /** Whether the host-side client was still running when it was closed. */
        public bool $hostClientWasRunning,
        /** Whether the in-container transport process was established gone. */
        public bool $terminated,
        /** What the container reported, in its own words. */
        public string $because,
        /** How many complete frames the consumer saw. */
        public int $frames,
        /** How many raw bytes arrived. */
        public int $bytes,
        /** Whether the subprocess had already ended on its own. */
        public bool $disconnected,
    ) {}

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'path' => $this->path,
            'host_client_was_running' => $this->hostClientWasRunning,
            'transport_terminated' => $this->terminated,
            'frames' => $this->frames,
            'bytes' => $this->bytes,
            'disconnected' => $this->disconnected,
            'because' => $this->because,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
