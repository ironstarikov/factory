<?php

namespace App\OpenCode;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What an invocation is estimated to have cost, from what it is known to have
 * used and what was being charged when it began.
 *
 * Two estimates, kept apart. The Factory's multiplies the usage in evidence by
 * {@see RecordedPricing}; the runtime's is the cost it reported itself. Where
 * both exist for the same piece of work they are compared, and neither is ever
 * put right from the other. **Neither is what a provider billed.**
 *
 * ## The arithmetic, which is the runtime's own
 *
 * Read out of the pinned 2.7.0 and followed exactly, because the token counts
 * are its counts. Its five categories do not overlap: cached tokens have been
 * taken out of `input`, and reasoning out of `output`. Reasoning is charged at
 * the output rate. A context price applies when input, cache reads and cache
 * writes together are *more* than its size, the largest such size wins, and it
 * replaces the flat price for the whole request.
 *
 * It departs from the runtime in one way. The runtime turns whatever it does
 * not know into zero: a model with no price, a cache rate nobody declared, a
 * provider that reported no usage. Here each of those is an amount that is not
 * known, and says why.
 *
 * ## Internal operations
 *
 * A title or a compaction is a model call that is no step. The runtime keeps a
 * record of a compaction, with its usage and model. Of a title it keeps only
 * what it added to the session's total, and the event that names it is never
 * published, so a title is recognised by elimination: see {@see self::leftover()}.
 */
final class InvocationExpenditure
{
    private const CATEGORIES = InvocationMetrics::TOKENS;

    /** Two figures closer than this are one figure and a floating-point sum. */
    private const TOLERANCE = '0.000000000001';

    private readonly RecordedPricing $pricing;

    /**
     * Every model call usage is known or expected for, once.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $items = [];

    /** Sessions in which an internal operation may have gone unseen. @var array<string, true> */
    private array $unseen = [];

    /**
     * @param  array<string, mixed>|null  $snapshot  The configuration recorded for the invocation.
     * @param  array<int, array<string, mixed>>  $steps
     * @param  array<string, array<string, mixed>>  $sessions
     * @param  array<string, bool>  $complete  Session => whether all of its work is established to be here.
     * @param  bool  $whole  Whether all of the invocation's is.
     * @param  bool  $heardAll  Whether nothing the events alone report can have been missed.
     * @param  bool  $unattributed  Whether there was work nobody could give an owner.
     * @param  Metric|null  $absent  Why there is no evidence, when there is none.
     */
    public function __construct(
        ?array $snapshot,
        array $steps,
        private readonly array $sessions,
        private readonly array $complete,
        private readonly bool $whole,
        private readonly bool $heardAll,
        private readonly bool $unattributed,
        private readonly ?Metric $absent,
    ) {
        $this->pricing = RecordedPricing::of($snapshot);

        foreach ($steps as $step) {
            $this->items[] = $this->step($step);
        }

        foreach ($sessions as $session) {
            array_push($this->items, ...$this->internal($session));
        }
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        $steps = array_filter($this->items, fn (array $item): bool => $item['kind'] === 'model_step');
        $internal = array_diff_key($this->items, $steps);
        $unseen = $this->unseen !== [];

        return [
            'currency' => $this->pricing->currency(),
            'pricing' => [
                'per_tokens' => $this->pricing->perTokens(),
                'recorded' => $this->pricing->coverage(),
                'rates' => $this->rates(),
            ],
            // An estimate, and never a statement of what was billed.
            'estimated' => [
                'total' => $this->estimate($this->items, $this->whole, $unseen),
                'model_steps' => $this->estimate($steps, $this->whole, false),
                'internal_operations' => $this->estimate($internal, $this->whole, $unseen),
                'by_category' => array_map(
                    fn (string $category): Metric => $this->estimate($this->items, $this->whole, $unseen, category: $category),
                    array_combine(array_keys(self::CATEGORIES), array_keys(self::CATEGORIES)),
                ),
            ],
            'native_reported' => [
                'total' => $this->native($this->items, $this->whole, $unseen),
                'model_steps' => $this->native($steps, $this->whole, false),
                'internal_operations' => $this->native($internal, $this->whole, $unseen),
            ],
            'comparison' => $this->comparison(),
            'unknown' => $this->unknown(),
            'by_agent' => $this->breakdown(['agent', 'operation']),
            'by_provider' => $this->breakdown(['provider']),
            'by_model' => $this->breakdown(['provider', 'model', 'variant']),
            // Each one's own, and never its descendants' as well.
            'by_session' => array_values(array_map(function (array $session): array {
                $items = array_filter($this->items, fn (array $item): bool => $item['session'] === $session['id']);
                $whole = $this->complete[$session['id']];

                return [
                    'session' => $session['id'],
                    'estimated' => $this->estimate($items, $whole, isset($this->unseen[$session['id']])),
                    'native_reported' => $this->native($items, $whole, isset($this->unseen[$session['id']])),
                ];
            }, $this->sessions)),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | What there was to pay for
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private function step(array $step): array
    {
        $read = fn (string $field): mixed => InvocationMetrics::reading($step, $field)[0] ?: null;
        $outcome = InvocationMetrics::stepOutcome($step)[0];

        return $this->item([
            'kind' => 'model_step', 'id' => $step['id'], 'session' => $step['session'],
            'agent' => $read('agent'), 'operation' => null,
            'provider' => $read('provider'), 'model' => $read('model'), 'variant' => $read('variant'),
            // What a provider may have charged for and nobody was told about.
            'gaps' => array_keys(array_filter([
                'failed_or_interrupted_attempts' => in_array($outcome, ['failed', 'interrupted'], true),
                'retried_attempts' => ($step['retries'] ?? 0) > 0,
            ])),
        ], array_map(fn (string $field): array => InvocationMetrics::reading($step, $field), self::CATEGORIES), InvocationMetrics::reading($step, 'cost'));
    }

    /**
     * The model calls of one session that were no step.
     *
     * A compaction has a record of its own. Whatever the session's total still
     * holds after those is ordinarily its title, which has none.
     *
     * @param  array<string, mixed>  $session
     * @return array<int, array<string, mixed>>
     */
    private function internal(array $session): array
    {
        $outside = $this->outside($session);
        $items = [];

        if ($outside === null) {
            $this->unseen[$session['id']] = true;
        }

        foreach ($session['compactions'] ?? [] as $compaction) {
            $items[] = $this->item([
                'kind' => 'internal_operation', 'id' => $compaction['id'], 'session' => $session['id'],
                'agent' => null, 'operation' => 'compaction',
                'gaps' => ($compaction['status'] ?? null) === 'completed' ? [] : ['failed_or_interrupted_attempts'],
            ] + $this->compactionModel($compaction, $session), array_map(
                fn (string $field): array => [$compaction[$field] ?? null, 'persisted'], self::CATEGORIES,
            ), [$compaction['cost'] ?? null, 'persisted']);

            foreach ($outside ?? [] as $field => $amount) {
                $outside[$field] = $field === 'cost'
                    ? $amount->minus(self::decimal($compaction[$field] ?? 0))
                    : $amount - ($compaction[$field] ?? 0);
            }
        }

        $left = array_diff_key($outside ?? [], ['cost' => true]);

        if (array_filter($left) !== []) {
            $items[] = $this->leftover($session['id'], $left, $outside['cost'] ?? null);
        }

        return $items;
    }

    /**
     * Usage in a session's total that nothing in the session accounts for.
     *
     * Called a title only if the runtime's own cost for it is what the title
     * model's recorded price makes of it. Otherwise it may be something else,
     * such as a compaction that was begun and thrown away on a dearer model,
     * and it is left without a price.
     *
     * @param  array<string, int>  $tokens
     * @return array<string, mixed>
     */
    private function leftover(string $session, array $tokens, ?BigDecimal $cost): array
    {
        $about = ['kind' => 'internal_operation', 'id' => null, 'session' => $session, 'agent' => null, 'gaps' => []];
        // Fewer than its own steps used is two accounts that disagree.
        $contested = min($tokens) < 0;
        $readings = array_map(
            fn (string $field): array => [$contested ? Metric::CONTESTED : $tokens[$field], 'persisted'], self::CATEGORIES,
        );
        $native = [$contested ? Metric::CONTESTED : $cost, 'persisted'];
        $model = $this->pricing->internalModel('title');

        if (! $contested && $cost !== null && is_array($model)) {
            $title = $this->item($about + ['operation' => 'title', 'inferred' => true] + $model, $readings, $native);
            $estimate = Metric::amount(array_values($title['charges']), true);
            // The runtime charges nothing where it has no price.
            $expected = $estimate->value
                ?? ($this->pricing->ratesFor(...$model) === 'pricing_not_declared' ? '0' : null);

            if ($expected !== null && $cost->minus($expected)->abs()->isLessThanOrEqualTo(self::TOLERANCE)) {
                return $title;
            }
        }

        return $this->item($about + [
            'operation' => 'not_identified', 'provider' => null, 'model' => null, 'variant' => null,
        ], $readings, $native);
    }

    /**
     * What a session's own total holds that its steps do not, when that total
     * is this invocation's and nothing else's.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, int|BigDecimal>|null
     */
    private function outside(array $session): ?array
    {
        $totals = $session['session_totals'] ?? [];

        if (($totals['cover'] ?? null) !== 'this_invocation'
            || ($session['persisted_records'] ?? null) !== PersistedEvidence::COMPLETE
            || ! isset($totals['tokens_input'])) {
            return null;
        }

        $outside = [];

        foreach (self::CATEGORIES as $field) {
            $outside[$field] = $session['usage_outside_steps'][$field] ?? 0;
        }

        if (isset($totals['cost'])) {
            $outside['cost'] = self::decimal($totals['cost']);

            foreach ($this->items as $item) {
                if ($item['session'] === $session['id'] && $item['persisted_cost'] !== null) {
                    $outside['cost'] = $outside['cost']->minus(self::decimal($item['persisted_cost']));
                }
            }

            // A difference between floating-point sums, and not a figure to the last digit.
            $outside['cost'] = $outside['cost']->toScale(12, RoundingMode::HalfUp);
        }

        return $outside;
    }

    /**
     * What a compaction ran on: what its record says, or what the recorded
     * configuration gave it, or the session's own model if it only had one.
     *
     * @param  array<string, mixed>  $compaction
     * @param  array<string, mixed>  $session
     * @return array{provider: string|null, model: string|null, variant: string|null}
     */
    private function compactionModel(array $compaction, array $session): array
    {
        $unknown = ['provider' => null, 'model' => null, 'variant' => null];
        $configured = isset($compaction['provider'], $compaction['model'])
            ? array_intersect_key($compaction, $unknown) + $unknown
            : $this->pricing->internalModel('compaction');

        if ($configured !== null) {
            return is_array($configured) ? $configured : $unknown;
        }

        $used = [];

        // A session need not say; a step that does not is one nobody can place.
        foreach ([...(isset($session['model']) ? [$session] : []), ...array_filter(
            $this->items, fn (array $item): bool => $item['kind'] === 'model_step' && $item['session'] === $session['id'],
        )] as $one) {
            $used[json_encode([$one['provider'] ?? null, $one['model'] ?? null])] = array_intersect_key($one, $unknown) + $unknown;
        }

        // A session that changed model does not say which one it was using.
        return count($used) === 1 ? reset($used) : $unknown;
    }

    /*
    |--------------------------------------------------------------------------
    | Pricing one model call
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<string, mixed>  $about
     * @param  array<string, array{0: int|false|null, 1: string}>  $tokens
     * @param  array{0: int|float|BigDecimal|false|null, 1: string}  $native
     * @return array<string, mixed>
     */
    private function item(array $about, array $tokens, array $native): array
    {
        $charges = $this->charges($about, $tokens);
        $cost = $native[0];

        return $about + [
            'tokens' => array_map(fn (array $reading): int|false|null => $reading[0], $tokens),
            'charges' => $charges,
            'native' => [
                is_bool($cost) || $cost === null ? $cost : self::shown(self::decimal($cost)), $native[1], 'cost_not_reported',
            ],
            // A session total can only be held against what was persisted.
            'persisted_cost' => is_bool($cost) || $native[1] === EvidenceReconciliation::OBSERVED ? null : $cost,
        ];
    }

    /**
     * What each token category came to, or why that is not known.
     *
     * @param  array<string, mixed>  $about
     * @param  array<string, array{0: int|false|null, 1: string}>  $tokens
     * @return array<string, array{0: string|false|null, 1: string, 2?: string}>
     */
    private function charges(array $about, array $tokens): array
    {
        $amounts = array_map(fn (array $reading): int|false|null => $reading[0], $tokens);
        // The runtime writes zeros for a provider that said nothing. A model
        // call that read nothing and wrote nothing did not happen.
        $silent = array_filter($amounts, fn (int|false|null $amount): bool => $amount !== 0) === [];
        $rates = match (true) {
            $about['operation'] === 'not_identified' => 'operation_not_identified',
            $about['provider'] === null || $about['model'] === null => 'model_not_established',
            default => $this->pricing->ratesFor($about['provider'], $about['model'], $about['variant']),
        };
        $rate = is_string($rates) ? $rates : self::applicable($rates, $amounts, $about['kind'] === 'model_step');
        $charges = [];

        foreach ($tokens as $category => [$amount, $source]) {
            $charged = is_string($rate) ? null : match ($category) {
                'cache_read' => $rate['cache']['read'] ?? null,
                'cache_write' => $rate['cache']['write'] ?? null,
                // The runtime has no rate for reasoning and charges it as output.
                'reasoning' => $rate['output'],
                default => $rate[$category],
            };

            $charges[$category] = match (true) {
                $amount === Metric::CONTESTED => [Metric::CONTESTED, $source],
                $silent, $amount === null, $amount < 0 => [null, $source, 'usage_not_reported'],
                $amount === 0 => ['0', $source],
                is_string($rate) => [null, $source, $rate],
                $charged === null => [null, $source, 'rate_not_declared'],
                default => [self::shown(
                    self::decimal($charged)->multipliedBy($amount)->dividedByExact($this->pricing->perTokens()),
                ), $source],
            };
        }

        // "At least nothing" is not something known about a call whose real
        // charges are not.
        return array_filter($charges, fn (array $charge): bool => ! is_string($charge[0])) === []
            ? $charges
            : array_filter($charges, fn (array $charge, string $category): bool => $amounts[$category] !== 0 || $silent, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The price of a request this size, or why there is not one.
     *
     * @param  array<int, array<string, mixed>>  $rates
     * @param  array<string, int|false|null>  $tokens
     * @param  bool  $single  Whether this was one request. An internal operation may have been several, added up.
     * @return array<string, mixed>|string
     */
    private static function applicable(array $rates, array $tokens, bool $single): array|string
    {
        $tiers = array_filter($rates, fn (array $rate): bool => isset($rate['tier']));
        $flat = array_find($rates, fn (array $rate): bool => ! isset($rate['tier']));

        if ($tiers !== []) {
            $context = 0;

            foreach (['input', 'cache_read', 'cache_write'] as $category) {
                if (! is_int($tokens[$category])) {
                    return 'context_size_not_known';
                }

                $context += $tokens[$category];
            }

            $tiers = array_filter($tiers, fn (array $rate): bool => $context > $rate['tier']['size']);

            if ($tiers !== [] && ! $single) {
                return 'context_size_not_known';
            }

            usort($tiers, fn (array $one, array $other): int => $other['tier']['size'] <=> $one['tier']['size']);
        }

        return $tiers[0] ?? $flat ?? 'pricing_not_declared';
    }

    /*
    |--------------------------------------------------------------------------
    | Adding up
    |--------------------------------------------------------------------------
    */

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  bool  $whole  Whether those are established to be every step there was.
     * @param  bool  $unseen  Whether an internal operation that belongs here may be missing.
     * @param  array<int, string>  $because  Anything else that may be missing.
     */
    private function estimate(array $items, bool $whole, bool $unseen, array $because = [], ?string $category = null): Metric
    {
        $charges = array_merge(...array_map(
            fn (array $item): array => array_values($category === null
                ? $item['charges']
                : array_intersect_key($item['charges'], [$category => true])),
            array_values($items),
        ));
        $steps = array_filter($items, fn (array $item): bool => $item['kind'] === 'model_step');

        return $this->absent ?? Metric::amount($charges, $whole, array_values(array_unique([
            ...array_merge(...array_column($items, 'gaps')),
            ...($steps !== [] && ! $this->heardAll ? ['retries_not_observable'] : []),
            ...($unseen ? ['usage_outside_steps_unknown'] : []),
            ...($this->unattributed && ! $whole ? ['unattributed_usage'] : []),
            ...$because,
        ])));
    }

    /**
     * What the runtime said the same things cost. Its silence about an attempt
     * is no reason to doubt what it did say, so this is only as incomplete as
     * the evidence.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, string>  $because
     */
    private function native(array $items, bool $whole, bool $unseen, array $because = []): Metric
    {
        return $this->absent ?? Metric::amount(
            array_column($items, 'native'), $whole, [...($unseen ? ['usage_outside_steps_unknown'] : []), ...$because],
        );
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<int, array<string, mixed>>
     */
    private function breakdown(array $fields): array
    {
        $groups = [];
        $byAgent = $fields[0] === 'agent';
        // What has no owner may be any group's. An internal operation is never
        // an agent's step, whether or not anybody knows which it was.
        $ownerless = array_filter($this->items, fn (array $item): bool => $byAgent
            ? $item['agent'] === null && $item['operation'] === null
            : $item[$fields[0]] === null || ! isset($item['model'])) !== [];

        foreach ($this->items as $item) {
            $identity = array_map(fn (string $field): ?string => $item[$field], array_combine($fields, $fields));
            $groups[json_encode($identity)]['identity'] = $identity;
            $groups[json_encode($identity)]['items'][] = $item;
        }

        return array_values(array_map(function (array $group) use ($byAgent, $ownerless): array {
            $because = $ownerless ? ['unattributed_usage'] : [];
            $unseen = $this->unseen !== [] && (! $byAgent || $group['identity']['operation'] !== null);

            return $group['identity'] + [
                'estimated' => $this->estimate($group['items'], $this->whole, $unseen, $because),
                'native_reported' => $this->native($group['items'], $this->whole, $unseen, $because),
            ];
        }, $groups));
    }

    /*
    |--------------------------------------------------------------------------
    | The two estimates, and what neither covers
    |--------------------------------------------------------------------------
    */

    /**
     * Hold the two against each other, one model call at a time.
     *
     * Totals could agree by accident, or differ because one of them is
     * missing something. Only calls both have a whole figure for are compared.
     *
     * @return array<string, mixed>
     */
    private function comparison(): array
    {
        $ours = $theirs = BigDecimal::zero();
        $compared = 0;
        $discrepancies = [];

        foreach ($this->items as $item) {
            $estimate = Metric::amount(array_values($item['charges']), true);

            // One that was recognised by its cost would only agree with itself.
            if ($estimate->value === null || ! is_string($item['native'][0]) || ($item['inferred'] ?? false)) {
                continue;
            }

            $compared++;
            $ours = $ours->plus($estimate->value);
            $theirs = $theirs->plus($item['native'][0]);
            $difference = BigDecimal::of($estimate->value)->minus($item['native'][0]);

            if ($difference->abs()->isGreaterThan(self::TOLERANCE)) {
                $discrepancies[] = self::identity($item) + [
                    'estimated' => $estimate->value, 'native_reported' => $item['native'][0],
                    'difference' => self::shown($difference),
                ];
            }
        }

        return [
            'state' => match (true) {
                $compared === 0 => 'not_comparable',
                $discrepancies === [] => 'agree',
                default => 'disagree',
            },
            'compared' => $compared,
            'not_comparable' => count($this->items) - $compared,
            'estimated' => self::shown($ours),
            'native_reported' => self::shown($theirs),
            'difference' => self::shown($ours->minus($theirs)),
            'discrepancies' => $discrepancies,
        ];
    }

    /**
     * Every model call with a cost that is not known, or not known to be all.
     *
     * In tokens, where there are any. There is no amount here, because an
     * amount is what is missing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function unknown(): array
    {
        $unknown = [];

        foreach ($this->items as $item) {
            $unpriced = array_filter($item['charges'], fn (array $charge): bool => ! is_string($charge[0]));
            $because = array_map(
                fn (array $charge): string => $charge[0] === Metric::CONTESTED ? 'conflicting_evidence' : $charge[2], $unpriced,
            );

            if ($unpriced !== [] || $item['gaps'] !== []) {
                $unknown[] = self::identity($item) + [
                    'because' => array_values(array_unique([...array_values($because), ...$item['gaps']])),
                    'unpriced_tokens' => (object) array_filter(array_intersect_key($item['tokens'], $unpriced)),
                ];
            }
        }

        return $unknown;
    }

    /**
     * The prices that were applied, or why there were none to apply.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rates(): array
    {
        $rates = [];

        foreach ($this->items as $item) {
            if ($item['provider'] !== null && $item['model'] !== null) {
                $found = $this->pricing->ratesFor($item['provider'], $item['model'], $item['variant']);
                $identity = array_intersect_key($item, ['provider' => true, 'model' => true, 'variant' => true]);
                $rates[json_encode($identity)] = $identity + (is_string($found) ? ['because' => $found] : ['cost' => $found]);
            }
        }

        return array_values($rates);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function identity(array $item): array
    {
        return array_intersect_key($item, array_flip([
            'kind', 'id', 'session', 'agent', 'operation', 'provider', 'model', 'variant',
        ]));
    }

    /** Exactly the number that was written down, and not the nearest binary one. */
    private static function decimal(int|float|BigDecimal $number): BigDecimal
    {
        return $number instanceof BigDecimal ? $number : BigDecimal::of((string) json_encode($number));
    }

    private static function shown(BigDecimal $number): string
    {
        return (string) $number->toScale(max(12, min($number->getScale(), 18)), RoundingMode::HalfUp)->strippedOfTrailingZeros();
    }
}
