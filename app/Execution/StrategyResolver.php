<?php

namespace App\Execution;

use App\Enums\QualificationStrategy;
use Illuminate\Contracts\Container\Container;

/**
 * Which class executes which recognised strategy.
 *
 * {@see QualificationStrategy} says what the Factory can recognise; this says
 * what it can execute, and the second is a subset of the first. A strategy
 * missing here is refused by name. It never falls back to another one.
 */
class StrategyResolver
{
    /**
     * The executable strategies, keyed by {@see QualificationStrategy} value.
     *
     * Empty: {@see ImplementFeature} exists, and is enabled once it can correct
     * and deliver what it makes.
     *
     * @var array<string, class-string<Strategy>>
     */
    private const IMPLEMENTATIONS = [];

    /** @param  array<string, class-string<Strategy>>  $implementations */
    public function __construct(
        private readonly Container $container,
        private readonly array $implementations = self::IMPLEMENTATIONS,
    ) {}

    /** Whether a recognised strategy is also one the Factory can execute. */
    public function implements(?string $identifier): bool
    {
        return isset($this->implementations[(string) $identifier]);
    }

    /**
     * The implementation of the strategy persisted on a request.
     *
     * @throws StrategyExecutionRefused
     */
    public function resolve(?string $identifier): Strategy
    {
        $strategy = QualificationStrategy::tryFrom((string) $identifier)
            ?? throw StrategyExecutionRefused::unrecognised($identifier);

        $implementation = $this->implementations[$strategy->value]
            ?? throw StrategyExecutionRefused::notImplemented($strategy);

        return $this->container->make($implementation);
    }
}
