<?php

namespace App\OpenCode;

use Brick\Math\BigDecimal;
use JsonSerializable;

/**
 * One measurement, and whether it is one.
 *
 * `value` is present **only when the whole of it is known**. Anything less has
 * a null there, so that adding up a column of these cannot quietly turn an
 * absence into a zero. What is known of an incomplete one is under `at_least`.
 *
 * | `state` | Meaning |
 * |---|---|
 * | `known` | Everything it covers was established. Zero means zero. |
 * | `partial` | Some of it was not reported, or not all of the work could be enumerated. |
 * | `conflicting` | Two sources disagree about some of it. The contested part is left out. |
 * | `unavailable` | Nothing establishes any of it. |
 * | `not_applicable` | The thing it would measure did not happen. |
 */
final readonly class Metric implements JsonSerializable
{
    public const KNOWN = 'known';

    public const PARTIAL = 'partial';

    public const CONFLICTING = 'conflicting';

    public const UNAVAILABLE = 'unavailable';

    public const NOT_APPLICABLE = 'not_applicable';

    /** A reading two sources disagree about, where a value or a label would be. */
    public const CONTESTED = false;

    /**
     * @param  int|string|array<string, int>|null  $value  A string is an amount of money, in decimal.
     * @param  int|string|array<string, int>|null  $atLeast
     * @param  array<int, string>  $because
     * @param  array<string, int>  $sources
     * @param  array<string, mixed>  $about
     */
    private function __construct(
        public string $state,
        public int|string|array|null $value = null,
        public int|string|array|null $atLeast = null,
        /** Why it is not known, as stable slugs. */
        public array $because = [],
        /** How many readings came from where. */
        public array $sources = [],
        public int $missing = 0,
        public int $conflicting = 0,
        /** How it was measured, where that changes what it means. */
        public array $about = [],
    ) {}

    /** @param  array<string, mixed>  $about */
    public static function known(int $value, array $about = []): self
    {
        return new self(self::KNOWN, value: $value, about: $about);
    }

    /** @param  array<string, mixed>  $about */
    public static function atLeast(int $value, string $because, array $about = []): self
    {
        return new self(self::PARTIAL, atLeast: $value, because: [$because], about: $about);
    }

    public static function unavailable(string $because): self
    {
        return new self(self::UNAVAILABLE, because: [$because]);
    }

    public static function notApplicable(string $because): self
    {
        return new self(self::NOT_APPLICABLE, because: [$because]);
    }

    /**
     * Add up one number across things that each have it, do not, or contest it.
     *
     * @param  array<int, array{0: int|false|null, 1: string}>  $readings  Each one's number, and where it came from.
     * @param  bool  $whole  Whether these are established to be all of the things there were.
     */
    public static function sum(array $readings, bool $whole, string $missing = 'not_reported'): self
    {
        return self::gather($readings, $whole, $missing, fn (array $numbers): int => array_sum($numbers));
    }

    /**
     * Count things by what each of them was.
     *
     * @param  array<int, array{0: string|false|null, 1: string}>  $readings  Each one's label, and where it came from.
     */
    public static function tally(array $readings, bool $whole, string $missing = 'not_reported'): self
    {
        return self::gather($readings, $whole, $missing, array_count_values(...));
    }

    /**
     * Add up money, exactly, across things that each have an amount, do not, or contest it.
     *
     * @param  array<int, array{0: string|false|null, 1: string, 2?: string}>  $readings  Each one's amount, where it
     *                                                                                    came from, and why there is none.
     * @param  array<int, string>  $because  What else may be missing that no reading stands for.
     */
    public static function amount(array $readings, bool $whole, array $because = []): self
    {
        return self::gather($readings, $whole, 'not_reported', fn (array $amounts): string => (string) array_reduce(
            $amounts, fn (BigDecimal $sum, string $amount): BigDecimal => $sum->plus($amount), BigDecimal::zero(),
        )->strippedOfTrailingZeros(), $because);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $shown = fn (int|string|array|null $value): int|string|object|null => is_array($value) ? (object) $value : $value;

        return ['state' => $this->state, 'value' => $shown($this->value)] + array_filter([
            'at_least' => $shown($this->atLeast),
            'missing' => $this->missing ?: null,
            'conflicting' => $this->conflicting ?: null,
            'because' => $this->because ?: null,
            'sources' => $this->sources ?: null,
        ], fn (mixed $value) => $value !== null) + $this->about;
    }

    /** One short phrase for an operator. */
    public function summary(string $unit = ''): string
    {
        $shown = fn (int|string|array $value): string => ! is_array($value) ? $value.$unit : ($value === []
            ? 'none'
            : implode(', ', array_map(fn ($label, $count) => $count.' '.$label, array_keys($value), $value)));
        $why = $this->because === [] ? '' : ' ('.implode(', ', $this->because).')';

        return match (true) {
            $this->value !== null => $shown($this->value)
                .(isset($this->about['resolution_ms']) ? ', to the second' : '')
                .(($this->about['finished'] ?? true) ? '' : ', and did not finish'),
            $this->atLeast !== null => $this->state.', at least '.$shown($this->atLeast).$why,
            default => str_replace('_', ' ', $this->state).$why,
        };
    }

    /**
     * @param  array<int, array{0: int|string|false|null, 1: string, 2?: string}>  $readings  The third is why that one is missing.
     * @param  array<int, string>  $also
     */
    private static function gather(array $readings, bool $whole, string $missing, callable $combine, array $also = []): self
    {
        $values = array_column($readings, 0);
        $known = array_filter($readings, fn (array $reading) => $reading[0] !== null && $reading[0] !== self::CONTESTED);
        $contested = count(array_keys($values, self::CONTESTED, true));
        $absent = count(array_keys($values, null, true));
        $combined = $combine(array_column($known, 0));

        $because = array_values(array_unique([
            ...($contested > 0 ? ['conflicting_evidence'] : []),
            ...array_map(
                fn (array $reading): string => $reading[2] ?? $missing,
                array_values(array_filter($readings, fn (array $reading): bool => $reading[0] === null)),
            ),
            ...$also,
            ...($whole ? [] : ['evidence_incomplete']),
        ]));

        return new self(
            state: match (true) {
                $because === [] => self::KNOWN,
                $contested > 0 => self::CONFLICTING,
                $known === [] => self::UNAVAILABLE,
                default => self::PARTIAL,
            },
            value: $because === [] ? $combined : null,
            atLeast: $because === [] || $known === [] ? null : $combined,
            because: $because,
            sources: array_count_values(array_column($known, 1)),
            missing: $absent,
            conflicting: $contested,
        );
    }
}
