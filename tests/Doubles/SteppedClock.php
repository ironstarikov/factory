<?php

namespace Tests\Doubles;

use App\Execution\MonotonicClock;

/** A clock that moves only when a test moves it. */
class SteppedClock extends MonotonicClock
{
    private int $now = 1_000_000_000;

    public function nanoseconds(): int
    {
        return $this->now;
    }

    public function advance(int $milliseconds): void
    {
        $this->now += $milliseconds * 1_000_000;
    }
}
