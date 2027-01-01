<?php

namespace App\OpenCode;

/**
 * How many native requests were made over one connection, and how long the
 * Factory waited for them.
 *
 * The wait is everything a request costs the Factory: confirming the
 * connection, starting a client inside the container, its handshake and the
 * answer. What share of that the server itself needed cannot be seen from here.
 */
final class RequestMeter
{
    public private(set) int $requests = 0;

    public private(set) int $waitedMs = 0;

    /** @param  int  $startedAt  An hrtime() reading from before the request. */
    public function record(int $startedAt): void
    {
        $this->requests++;
        $this->waitedMs += (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
