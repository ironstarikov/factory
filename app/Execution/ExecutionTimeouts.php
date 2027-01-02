<?php

namespace App\Execution;

use App\Enums\QualificationStrategy;

/**
 * How long an execution job may need, against how long it is given.
 *
 * The one place these figures are added up. A running strategy keeps time back
 * by them, the execution job refuses to begin one they do not fit, and the
 * Doctor reports them.
 *
 * Every figure but the strategy's duration is a ceiling the steps already have,
 * and their sum is an allowance. It is not a promise that the work ends within
 * it: some steps run more than one command under the same ceiling, and nothing
 * here stops PHP that is running. The job timeout is what does that.
 */
final readonly class ExecutionTimeouts
{
    private function __construct(
        /** Source acquisition and environment provisioning, which run one after the other. */
        public int $preparation,
        /** The cooperative allowance of the strategy. */
        public int $strategy,
        /** What an invocation begun near the end of it may add: the first installation, and being stopped. */
        public int $overrun,
        public int $margin,
        /** The hard limit, after which the worker kills itself. */
        public int $job,
        /** When the queue hands the job to another worker. Null when the connection does not say. */
        public ?int $retryAfter,
        public string $connection,
    ) {}

    /**
     * The timeouts one strategy would be executed under.
     *
     * @param  int|null  $job  The timeout a job was dispatched with, which a later configuration change does not alter.
     * @param  string|null  $connection  The queue connection it was delivered by.
     *
     * @throws StrategyExecutionRefused When the strategy's limits are not usable.
     */
    public static function for(string $strategy, ?int $job = null, ?string $connection = null): self
    {
        return self::containing(StrategyConstraints::for($strategy)->maximumDuration, $job, $connection);
    }

    /**
     * The timeouts of whichever recognised strategy may take the longest.
     *
     * @throws StrategyExecutionRefused When any strategy's limits are not usable.
     */
    public static function longest(): self
    {
        return self::containing(max(array_map(
            fn (QualificationStrategy $strategy): int => StrategyConstraints::for($strategy->value)->maximumDuration,
            QualificationStrategy::cases(),
        )));
    }

    private static function containing(int $strategy, ?int $job = null, ?string $connection = null): self
    {
        $connection ??= (string) config('queue.default');
        $retryAfter = config('queue.connections.'.$connection.'.retry_after');

        return new self(
            preparation: (int) config('factory.git.timeout') + (int) config('factory.devcontainer.provision_timeout'),
            strategy: $strategy,
            overrun: self::seconds('download_timeout', 'install_timeout') + (int) ceil(self::closingMs(publish: true) / 1000),
            margin: max(0, (int) config('factory.execution.margin')),
            job: $job ?? (int) config('factory.execution.job_timeout'),
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
            connection: $connection,
        );
    }

    /** The least the job timeout may be. */
    public function required(): int
    {
        return $this->preparation + $this->strategy + $this->overrun + $this->margin;
    }

    /** Why no strategy may be executed under these, or null when one may. */
    public function problem(): ?string
    {
        return match (true) {
            ! function_exists('pcntl_alarm') => 'PHP\'s "pcntl" extension is not available, and without it a queue '
                .'worker does not enforce any job timeout',
            $this->job < $this->required() => sprintf(
                'The execution job timeout of %ds does not cover what the job contains: preparation (%ds), the '
                    .'strategy\'s own allowance (%ds), installing the runtime and stopping it properly (%ds) and a '
                    .'margin (%ds) run one after the other, so it must be at least %ds. Raise '
                    .'FACTORY_EXECUTION_JOB_TIMEOUT, or lower the strategy\'s "maximum_duration"',
                $this->job, $this->preparation, $this->strategy, $this->overrun, $this->margin, $this->required(),
            ),
            $this->retryAfter === null => sprintf(
                'The queue connection [%s] states no "retry_after", so it is not established that a job still running '
                    .'would not be handed to a second worker',
                $this->connection,
            ),
            $this->retryAfter <= $this->job => sprintf(
                'The queue redelivers a reserved job after %ds, which is not longer than the %ds an execution attempt '
                    .'may run. Work still in progress would be handed to a second worker. Raise the "retry_after" of '
                    .'the [%s] queue connection above the execution job timeout',
                $this->retryAfter, $this->job, $this->connection,
            ),
            default => null,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | What one invocation takes besides the work
    |--------------------------------------------------------------------------
    |
    | The first installation in a container can exceed what is allowed for
    | opening, which is why a strategy looks at the time again before anything
    | is submitted, and why the job allows for it separately.
    |
    */

    /** The least time an invocation is worth beginning with. */
    public static function invocationMs(bool $publish): int
    {
        return self::openingMs() + self::minimumWorkMs() + self::closingMs($publish);
    }

    public static function minimumWorkMs(): int
    {
        return max(1, (int) config('factory.strategy.minimum_work')) * 1000;
    }

    /** Interruption, evidence and shutdown, once the work is over. */
    public static function closingMs(bool $publish): int
    {
        return 1000 * self::seconds(
            'execution.interruption.deadline',
            'execution.interruption.cleanup_deadline',
            'reconciliation.deadline',
            'server.shutdown_timeout',
            ...($publish ? ['publishing.timeout'] : []),
        ) + max(0, (int) config('factory.opencode.collection.final_drain'));
    }

    private static function openingMs(): int
    {
        return 1000 * self::seconds('server.startup_timeout', 'readiness.timeout', 'collection.subscription_timeout');
    }

    private static function seconds(string ...$settings): int
    {
        return array_sum(array_map(
            fn (string $setting): int => max(1, (int) config('factory.opencode.'.$setting)), $settings,
        ));
    }
}
