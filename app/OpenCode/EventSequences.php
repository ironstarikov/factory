<?php

namespace App\OpenCode;

/**
 * What the runtime's own numbering says about which events were not seen.
 *
 * Every durable event carries its position within one aggregate — one session
 * — so a number that never arrives is observable. That is all it is. Two
 * things were measured against the pinned runtime that a reader of these gaps
 * has to know:
 *
 * **A gap is not proof of a lost event.** Generating a title or compacting a
 * context persists a `session.usage.recorded` event that takes a number and
 * is not published, so an invocation that lost nothing still skips one. It is
 * followed by a `session.usage.updated` that no finished step accounts for,
 * which is what {@see self::gaps()} looks for. A gap that matches is reported
 * as *consistent with* that and is still reported.
 *
 * **No gap is not proof of none lost.** Token fragments, tool progress, job
 * updates and usage totals carry no position, and neither does an event lost
 * after the last one seen.
 *
 * Aggregates are never compared with each other: there is no order between
 * sessions to check.
 */
final class EventSequences
{
    /** @var array<string, array{high: int, segment: int, joined: int, usage: int, steps: int}> */
    private array $aggregates = [];

    /** @var array<int, array{aggregate: string, from: int, to: int, disconnected: bool}> */
    private array $gaps = [];

    /**
     * Take one position into account.
     *
     * @param  int  $segment  Which subscription it arrived on.
     * @return array{state: 'first'|'next'|'gap'|'late'|'duplicate', from?: int, to?: int, disconnected?: bool}
     */
    public function observe(string $aggregate, int $sequence, int $segment): array
    {
        $known = $this->aggregates[$aggregate] ?? null;

        if ($known === null) {
            $this->aggregates[$aggregate] = [
                'high' => $sequence, 'segment' => $segment, 'joined' => $sequence, 'usage' => 0, 'steps' => 0,
            ];

            return ['state' => 'first'];
        }

        if ($sequence <= $known['high']) {
            return ['state' => $this->fill($aggregate, $sequence) ? 'late' : 'duplicate'];
        }

        $this->aggregates[$aggregate]['high'] = $sequence;
        $this->aggregates[$aggregate]['segment'] = $segment;

        if ($sequence === $known['high'] + 1) {
            return ['state' => 'next'];
        }

        $gap = [
            'from' => $known['high'] + 1,
            'to' => $sequence - 1,
            'disconnected' => $known['segment'] !== $segment,
        ];

        $this->gaps[] = ['aggregate' => $aggregate] + $gap;

        return ['state' => 'gap'] + $gap;
    }

    /** Count what tells an unpublished usage record apart from a missing event. */
    public function account(NativeEvent $event): void
    {
        $counter = match ($event->type) {
            'session.usage.updated' => 'usage',
            'session.step.ended' => 'steps',
            default => null,
        };

        if ($counter !== null && isset($this->aggregates[(string) $event->sessionId])) {
            $this->aggregates[(string) $event->sessionId][$counter]++;
        }
    }

    /**
     * Every number still missing, and whether the runtime withholding one of
     * its own usage records would account for it.
     *
     * @return array<int, array{aggregate: string, from: int, to: int, disconnected: bool, unpublished_usage: bool}>
     */
    public function gaps(): array
    {
        $unpublished = array_map(fn (array $a) => max(0, $a['usage'] - $a['steps']), $this->aggregates);

        return array_map(function (array $gap) use (&$unpublished): array {
            $consistent = ! $gap['disconnected']
                && $gap['from'] === $gap['to']
                && $unpublished[$gap['aggregate']]-- > 0;

            return $gap + ['unpublished_usage' => $consistent];
        }, array_values($this->gaps));
    }

    /**
     * Sessions whose first observed event was not their first event.
     *
     * Ordinary for a continued session, whose history precedes the
     * subscription. For one created during it, the beginning was missed.
     *
     * @return array<string, int>
     */
    public function joined(): array
    {
        return array_filter(array_map(fn (array $a) => $a['joined'], $this->aggregates));
    }

    /** How far each aggregate was followed. @return array<string, int> */
    public function highest(): array
    {
        return array_map(fn (array $a) => $a['high'], $this->aggregates);
    }

    /** Whether this position was missing, which it no longer is. */
    private function fill(string $aggregate, int $sequence): bool
    {
        foreach ($this->gaps as $index => $gap) {
            if ($gap['aggregate'] !== $aggregate || $sequence < $gap['from'] || $sequence > $gap['to']) {
                continue;
            }

            $remaining = [];

            if ($gap['from'] < $sequence) {
                $remaining[] = ['to' => $sequence - 1] + $gap;
            }

            if ($gap['to'] > $sequence) {
                $remaining[] = ['from' => $sequence + 1] + $gap;
            }

            array_splice($this->gaps, $index, 1, $remaining);

            return true;
        }

        return false;
    }
}
