<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\Metric;
use PHPUnit\Framework\TestCase;

class MetricTest extends TestCase
{
    public function test_a_sum_is_a_value_only_when_every_part_of_it_is_known(): void
    {
        $known = Metric::sum([[3, 'corroborated'], [0, 'recovered']], true);

        $this->assertSame([Metric::KNOWN, 3, null], [$known->state, $known->value, $known->atLeast]);
        $this->assertSame(['corroborated' => 1, 'recovered' => 1], $known->sources);

        $missing = Metric::sum([[3, 'corroborated'], [null, 'corroborated']], true, 'usage_not_reported');

        $this->assertSame([Metric::PARTIAL, null, 3], [$missing->state, $missing->value, $missing->atLeast]);
        $this->assertSame(['usage_not_reported'], $missing->because);
        $this->assertSame(1, $missing->missing);
    }

    public function test_nothing_known_is_not_zero_and_nothing_there_is(): void
    {
        $unreported = Metric::sum([[null, 'observed']], true);

        $this->assertSame([Metric::UNAVAILABLE, null, null], [$unreported->state, $unreported->value, $unreported->atLeast]);
        $this->assertSame(Metric::UNAVAILABLE, Metric::sum([], false)->state);
        $this->assertSame(0, Metric::sum([], true)->value);
    }

    public function test_a_contested_part_is_left_out_and_outranks_a_missing_one(): void
    {
        $metric = Metric::sum([[5, 'observed'], [Metric::CONTESTED, 'corroborated'], [null, 'observed']], false);

        $this->assertSame([Metric::CONFLICTING, null, 5], [$metric->state, $metric->value, $metric->atLeast]);
        $this->assertSame(['conflicting_evidence', 'not_reported', 'evidence_incomplete'], $metric->because);
    }

    public function test_a_tally_keeps_the_unknown_out_of_every_count(): void
    {
        $metric = Metric::tally([['completed', 'observed'], [null, 'observed'], ['completed', 'observed']], true);

        $this->assertNull($metric->value);
        $this->assertSame(['completed' => 2], $metric->atLeast);
        $this->assertSame(1, $metric->missing);
    }

    public function test_an_empty_tally_is_an_object_in_json_and_an_unknown_value_is_an_explicit_null(): void
    {
        $this->assertSame('{"state":"known","value":{}}', json_encode(Metric::tally([], true)));
        $this->assertSame(
            '{"state":"unavailable","value":null,"because":["not_measured"]}',
            json_encode(Metric::unavailable('not_measured')),
        );
    }
}
