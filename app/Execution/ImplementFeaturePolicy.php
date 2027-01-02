<?php

namespace App\Execution;

use App\Enums\FeatureDelivery;

/**
 * Whether features are implemented at all, what delivering one takes and how
 * often a rejected one may be corrected, as the administrator configured it.
 *
 * Settled once, before the request is claimed. Nothing a caller submitted, a
 * model wrote or a repository is registered with has any part in it. A mode
 * that is missing or misspelt is refused, and is never read as one of the others.
 */
final readonly class ImplementFeaturePolicy
{
    private const SETTINGS = 'factory.strategy.implement_feature.';

    private function __construct(
        public FeatureDelivery $delivery,
        public int $maximumCorrections,
    ) {}

    /** @throws StrategyExecutionRefused When the configuration is not usable. */
    public static function configured(): self
    {
        $mode = config(self::SETTINGS.'mode');
        $corrections = config(self::SETTINGS.'maximum_corrections');
        $delivery = is_string($mode) ? FeatureDelivery::tryFrom($mode) : null;

        if ($delivery === null) {
            throw StrategyExecutionRefused::invalidConstraints(sprintf(
                '"%smode" is not one of %s', self::SETTINGS, implode(', ', array_column(FeatureDelivery::cases(), 'value')),
            ));
        }

        if ((! is_int($corrections) && ! is_string($corrections))
            || preg_match('/\A(0|[1-9]\d{0,2})\z/', (string) $corrections) !== 1) {
            throw StrategyExecutionRefused::invalidConstraints(
                '"'.self::SETTINGS.'maximum_corrections" is not zero or a positive whole number'
            );
        }

        return new self($delivery, (int) $corrections);
    }

    /** Whether it is switched off, as opposed to configured in a way nobody can act on. */
    public static function disabled(): bool
    {
        return config(self::SETTINGS.'mode') === FeatureDelivery::Disabled->value;
    }

    /** How many invocations it takes when nothing has to be corrected. Each correction takes two more. */
    public function ordinaryInvocations(): int
    {
        return $this->delivery === FeatureDelivery::PullRequest ? 3 : 2;
    }
}
