<?php

namespace App\Execution;

use App\Enums\QualificationStrategy;
use App\OpenCode\RecordedPricing;
use Brick\Math\BigDecimal;

/**
 * What one strategy execution may use, as the administrator configured it.
 *
 * Settled once, when the execution begins, and recorded on the request. A limit
 * that is missing, misspelt or not a positive number is refused rather than
 * read as no limit.
 */
final readonly class StrategyConstraints
{
    /** The only currency the recorded pricing can be in. */
    public const CURRENCY = RecordedPricing::CURRENCY;

    private const LIMITS = ['maximum_duration', 'maximum_invocations', 'expenditure_threshold'];

    /** @param  array<int, string>  $overridden  The limits this strategy has of its own. */
    private function __construct(
        /** In seconds, for the whole execution. */
        public int $maximumDuration,
        public int $maximumInvocations,
        /** An exact decimal amount in {@see self::CURRENCY}. Further work is not admitted once it is reached. */
        public string $expenditureThreshold,
        public array $overridden = [],
    ) {}

    /** @throws StrategyExecutionRefused When the configuration is not usable. */
    public static function for(string $strategy): self
    {
        $limits = self::limitsIn(config('factory.strategy.limits'), 'factory.strategy.limits');
        $overrides = config('factory.strategy.overrides');

        if (! is_array($overrides)) {
            throw StrategyExecutionRefused::invalidConstraints('"factory.strategy.overrides" is not a list of strategies');
        }

        foreach (array_keys($overrides) as $name) {
            if (QualificationStrategy::tryFrom((string) $name) === null) {
                throw StrategyExecutionRefused::invalidConstraints(sprintf(
                    '"factory.strategy.overrides" names [%s], which is not a strategy the Factory recognises', $name,
                ));
            }
        }

        $own = self::limitsIn($overrides[$strategy] ?? [], 'factory.strategy.overrides.'.$strategy);
        $effective = $own + $limits;

        foreach (self::LIMITS as $limit) {
            if (! array_key_exists($limit, $effective)) {
                throw StrategyExecutionRefused::invalidConstraints(sprintf('no "%s" is configured', $limit));
            }
        }

        return new self(
            maximumDuration: self::whole($effective['maximum_duration'], 'maximum_duration'),
            maximumInvocations: self::whole($effective['maximum_invocations'], 'maximum_invocations'),
            expenditureThreshold: self::amount($effective['expenditure_threshold']),
            overridden: array_keys($own),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'maximum_duration_seconds' => $this->maximumDuration,
            'maximum_invocations' => $this->maximumInvocations,
            'expenditure_threshold' => $this->expenditureThreshold,
            'currency' => self::CURRENCY,
            'overridden' => $this->overridden,
        ];
    }

    /** @return array<string, mixed> */
    private static function limitsIn(mixed $limits, string $where): array
    {
        if (! is_array($limits)) {
            throw StrategyExecutionRefused::invalidConstraints(sprintf('"%s" is not a set of limits', $where));
        }

        // A misspelt override would otherwise leave the default in force.
        $unknown = array_diff(array_keys($limits), self::LIMITS);

        if ($unknown !== []) {
            throw StrategyExecutionRefused::invalidConstraints(sprintf(
                '"%s" sets [%s], and the limits are %s', $where, implode('], [', $unknown), implode(', ', self::LIMITS),
            ));
        }

        return $limits;
    }

    private static function whole(mixed $value, string $limit): int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9]\d{0,8}\z/', (string) $value) !== 1) {
            throw StrategyExecutionRefused::invalidConstraints(sprintf('"%s" is not a positive whole number', $limit));
        }

        return (int) $value;
    }

    /** A float is refused: it has already lost the decimal it was written as. */
    private static function amount(mixed $value): string
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A\d{1,12}(\.\d{1,12})?\z/', (string) $value) !== 1
            || BigDecimal::of($value)->isZero()) {
            throw StrategyExecutionRefused::invalidConstraints(
                '"expenditure_threshold" is not a positive amount written as a decimal string'
            );
        }

        return (string) BigDecimal::of($value);
    }
}
