<?php

namespace App\Execution;

use App\Enums\QualificationStrategy;
use Illuminate\Contracts\Container\Container;

/**
 * Which class executes which recognised strategy.
 *
 * {@see QualificationStrategy} says what the Factory can recognise; this says
 * what it can execute, and the second is a subset of the first. A strategy
 * missing here, or switched off, is refused by name. It never falls back to
 * another one.
 */
class StrategyResolver
{
    /**
     * The executable strategies, keyed by {@see QualificationStrategy} value.
     *
     * @var array<string, class-string<Strategy>>
     */
    private const IMPLEMENTATIONS = [
        QualificationStrategy::ImplementFeature->value => ImplementFeature::class,
    ];

    /** @param  array<string, class-string<Strategy>>  $implementations */
    public function __construct(
        private readonly Container $container,
        private readonly array $implementations = self::IMPLEMENTATIONS,
    ) {}

    /**
     * Why the Factory does not execute a strategy, as the reason it would be
     * refused for; null when it does.
     */
    public function unavailable(?string $identifier): ?string
    {
        $implementation = $this->implementations[(string) $identifier] ?? null;

        return match (true) {
            $implementation === null => StrategyExecutionRefused::STRATEGY_NOT_IMPLEMENTED,
            $implementation === ImplementFeature::class && ImplementFeaturePolicy::disabled() => StrategyExecutionRefused::STRATEGY_DISABLED,
            default => null,
        };
    }

    /**
     * The implementation of the strategy persisted on a request.
     *
     * @throws StrategyExecutionRefused Also when the strategy's own configuration is not usable.
     */
    public function resolve(?string $identifier): Strategy
    {
        $strategy = QualificationStrategy::tryFrom((string) $identifier)
            ?? throw StrategyExecutionRefused::unrecognised($identifier);

        return match ($this->unavailable($strategy->value)) {
            StrategyExecutionRefused::STRATEGY_NOT_IMPLEMENTED => throw StrategyExecutionRefused::notImplemented($strategy),
            StrategyExecutionRefused::STRATEGY_DISABLED => throw StrategyExecutionRefused::disabled($strategy),
            default => $this->container->make($this->implementations[$strategy->value]),
        };
    }
}
