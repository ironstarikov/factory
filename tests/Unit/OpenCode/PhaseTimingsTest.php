<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\PhaseTimings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class PhaseTimingsTest extends TestCase
{
    public function test_a_step_is_called_once_and_what_it_returned_is_returned(): void
    {
        $calls = 0;
        $timings = new PhaseTimings(hrtime(true));

        $result = $timings->measure('one', function () use (&$calls): string {
            usleep(5_000);

            return 'result '.++$calls;
        });

        $this->assertSame('result 1', $result);
        $this->assertTrue($timings->toArray()['phases']['one']['finished']);
        $this->assertGreaterThanOrEqual(5, $timings->toArray()['phases']['one']['ms']);
        $this->assertGreaterThanOrEqual(5, $timings->toArray()['total_ms']);
    }

    public function test_a_step_that_raises_still_raises_and_is_recorded_as_unfinished(): void
    {
        $timings = new PhaseTimings(hrtime(true));
        $failure = new RuntimeException('exactly this');

        try {
            $timings->measure('one', fn () => throw $failure);
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $e) {
            $this->assertSame($failure, $e);
        }

        $this->assertFalse($timings->toArray()['phases']['one']['finished']);
    }
}
