<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\EventSequences;
use App\OpenCode\NativeEvent;
use PHPUnit\Framework\TestCase;

class EventSequencesTest extends TestCase
{
    private const ROOT = 'ses_root1';

    private const CHILD = 'ses_child1';

    public function test_a_contiguous_sequence_has_no_gaps_and_sessions_are_never_compared(): void
    {
        $sequences = new EventSequences;

        foreach ([[self::ROOT, 0], [self::ROOT, 1], [self::CHILD, 0], [self::ROOT, 2], [self::CHILD, 1]] as [$session, $seq]) {
            $this->assertContains($sequences->observe($session, $seq, 1)['state'], ['first', 'next']);
        }

        $this->assertSame([], $sequences->gaps());
        $this->assertSame([self::ROOT => 2, self::CHILD => 1], $sequences->highest());
    }

    public function test_a_gap_is_reported_with_exactly_what_is_missing(): void
    {
        $sequences = new EventSequences;
        $sequences->observe(self::ROOT, 0, 1);

        $this->assertSame(
            ['state' => 'gap', 'from' => 1, 'to' => 3, 'disconnected' => false],
            $sequences->observe(self::ROOT, 4, 1),
        );
        $this->assertFalse($sequences->gaps()[0]['unpublished_usage']);
    }

    public function test_a_repeated_position_is_a_duplicate_and_a_missing_one_that_arrives_is_late(): void
    {
        $sequences = new EventSequences;

        foreach ([0, 5] as $seq) {
            $sequences->observe(self::ROOT, $seq, 1);
        }

        $this->assertSame('late', $sequences->observe(self::ROOT, 3, 1)['state']);
        $this->assertSame('duplicate', $sequences->observe(self::ROOT, 3, 1)['state']);
        $this->assertSame('duplicate', $sequences->observe(self::ROOT, 5, 1)['state']);

        $missing = array_map(fn (array $gap) => [$gap['from'], $gap['to']], $sequences->gaps());
        $this->assertSame([[1, 2], [4, 4]], $missing);
    }

    public function test_one_skipped_number_is_consistent_with_a_usage_record_the_runtime_does_not_publish(): void
    {
        $sequences = $this->withUsage(steps: 1, usage: 2);
        $sequences->observe(self::ROOT, 2, 1);
        $sequences->observe(self::ROOT, 4, 1);

        // One unpublished record accounts for one gap, and not for two.
        $this->assertSame([true, false], array_column($sequences->gaps(), 'unpublished_usage'));
    }

    public function test_nothing_accounts_for_a_gap_when_every_usage_total_follows_a_step(): void
    {
        $sequences = $this->withUsage(steps: 2, usage: 2);
        $sequences->observe(self::ROOT, 2, 1);

        $this->assertSame([false], array_column($sequences->gaps(), 'unpublished_usage'));
    }

    public function test_a_gap_across_a_disconnection_is_never_explained_away(): void
    {
        $sequences = $this->withUsage(steps: 0, usage: 5);
        $sequences->observe(self::ROOT, 2, 2);

        $this->assertTrue($sequences->gaps()[0]['disconnected']);
        $this->assertFalse($sequences->gaps()[0]['unpublished_usage']);
    }

    public function test_a_session_first_seen_part_way_through_is_reported_as_joined(): void
    {
        $sequences = new EventSequences;
        $sequences->observe(self::ROOT, 7, 1);
        $sequences->observe(self::CHILD, 0, 1);

        $this->assertSame([self::ROOT => 7], $sequences->joined());
        $this->assertSame([], $sequences->gaps());
    }

    private function withUsage(int $steps, int $usage): EventSequences
    {
        $sequences = new EventSequences;
        $sequences->observe(self::ROOT, 0, 1);

        foreach (['session.step.ended' => $steps, 'session.usage.updated' => $usage] as $type => $times) {
            for ($i = 0; $i < $times; $i++) {
                $event = NativeEvent::read((string) json_encode(['type' => $type, 'data' => ['sessionID' => 'ses_root1']]));
                $this->assertInstanceOf(NativeEvent::class, $event);
                $sequences->account($event);
            }
        }

        return $sequences;
    }
}
