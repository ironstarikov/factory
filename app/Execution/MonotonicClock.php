<?php

namespace App\Execution;

/** Elapsed time that a change to the host's clock cannot move. */
class MonotonicClock
{
    public function nanoseconds(): int
    {
        return hrtime(true);
    }
}
