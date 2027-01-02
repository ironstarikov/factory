<?php

namespace App\Execution;

use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\OpenCodeException;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * One strategy execution while it runs: its identity, what it may use, and the
 * way it invokes engineering work.
 *
 * {@see self::invoke()} is {@see EngineeringOperation::invoke()} on behalf of
 * this execution. The checks are made by the operation, which refuses work in
 * this workspace that does not come with this object, so a strategy neither
 * repeats them nor gets past them by reaching for the operation itself.
 *
 * Time is cooperative. It decides what may begin and how long the runtime may
 * work; it does not stop PHP that is running, and never cuts short the
 * shutdown of a server.
 */
final class StrategyExecution
{
    private readonly int $startedAt;

    /** @var array<int, array{reason: string, at: string}> */
    private array $refusals = [];

    public function __construct(
        public readonly string $id,
        public readonly StrategyConstraints $constraints,
        private readonly FactoryRequest $request,
        private readonly EngineeringOperation $operation,
        private readonly StrategyExpenditure $expenditure,
        private readonly MonotonicClock $clock,
    ) {
        $this->startedAt = $clock->nanoseconds();
    }

    /**
     * Perform one engineering invocation within this execution.
     *
     * @param  string|null  $sessionId  An existing native session to continue.
     * @param  int|null  $deadlineMs  How long the runtime may work. Shortened when less of the execution is left.
     * @param  bool  $publish  Whether this one invocation may publish.
     *
     * @throws StrategyConstraintReached When this execution may begin no more work.
     * @throws OpenCodeException When the invocation was refused for any other reason.
     */
    public function invoke(
        string $agent,
        string $prompt,
        ?string $model = null,
        ?string $variant = null,
        ?string $sessionId = null,
        ?int $deadlineMs = null,
        bool $publish = false,
    ): InvocationOutcome {
        return $this->operation->invoke(
            $this->request, $agent, $prompt, $model, $variant, $sessionId, $deadlineMs, $publish, strategy: $this,
        );
    }

    public function elapsedMs(): int
    {
        return intdiv($this->clock->nanoseconds() - $this->startedAt, 1_000_000);
    }

    /** What is left of the execution. An invocation may use less of it: ending one properly takes time too. */
    public function remainingMs(): int
    {
        return max(0, $this->constraints->maximumDuration * 1000 - $this->elapsedMs());
    }

    /**
     * Every invocation admitted under this execution, oldest first.
     *
     * @return Collection<int, EngineeringInvocation>
     */
    public function invocations(): Collection
    {
        return EngineeringInvocation::query()
            ->where('strategy_execution_id', $this->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /*
    |--------------------------------------------------------------------------
    | Admission, for the operation
    |--------------------------------------------------------------------------
    */

    /**
     * Whether one more invocation may begin.
     *
     * @return int How many were admitted before it. The record is only opened while that is still the number.
     *
     * @throws StrategyConstraintReached
     */
    public function admit(bool $publish = false): int
    {
        $invocations = $this->invocations();
        $unsettled = $invocations->first(fn (EngineeringInvocation $invocation): bool => $invocation->unsettled() !== null);

        if ($unsettled !== null) {
            throw $this->refusal(StrategyConstraintReached::UNRESOLVED, sprintf(
                'Engineering invocation [%s] of this execution is not accounted for (%s).',
                $unsettled->getKey(), $unsettled->unsettled(),
            ));
        }

        $required = self::openingMs() + self::minimumWorkMs() + self::closingMs($publish);

        if ($this->remainingMs() < $required) {
            throw $this->refusal(StrategyConstraintReached::DURATION, sprintf(
                '%d ms of the execution are left, and an invocation needs %d ms to be prepared, work and be stopped.',
                $this->remainingMs(), $required,
            ));
        }

        if ($invocations->count() >= $this->constraints->maximumInvocations) {
            throw $this->refusal(StrategyConstraintReached::INVOCATIONS, sprintf(
                'All %d engineering invocations this execution may make have been made.', $this->constraints->maximumInvocations,
            ));
        }

        $this->admitExpenditure($invocations);

        return $invocations->count();
    }

    /**
     * Whether there is still time to submit, once the runtime is ready.
     *
     * Asked again because preparing took however long it took.
     */
    public function permitsSubmission(bool $publish): bool
    {
        if ($this->workingTimeMs($publish) >= self::minimumWorkMs()) {
            return true;
        }

        $this->refusal(StrategyConstraintReached::DURATION, 'Preparing the runtime used the time the work needed.');

        return false;
    }

    /** How long the runtime may work, out of what was asked for and what is left. */
    public function deadlineMs(?int $requested, bool $publish): int
    {
        return max(1, min(
            $requested ?? max(1, (int) config('factory.opencode.execution.deadline')) * 1000,
            $this->workingTimeMs($publish),
        ));
    }

    /** What is left of the execution after keeping back what ending an invocation properly may take. */
    private function workingTimeMs(bool $publish): int
    {
        return $this->remainingMs() - self::closingMs($publish);
    }

    /** @param  Collection<int, EngineeringInvocation>  $invocations */
    private function admitExpenditure(Collection $invocations): void
    {
        $estimated = $this->expenditure->of($invocations)['estimated'];
        $established = $estimated->value ?? $estimated->atLeast;
        $threshold = $this->constraints->expenditureThreshold;

        if ($established !== null && BigDecimal::of($established)->isGreaterThanOrEqualTo($threshold)) {
            throw $this->refusal(StrategyConstraintReached::EXPENDITURE, sprintf(
                'This execution is estimated to have cost at least %s %s, and its threshold is %s.',
                $established, StrategyConstraints::CURRENCY, $threshold,
            ));
        }

        if ($estimated->value === null) {
            throw $this->refusal(StrategyConstraintReached::EXPENDITURE_NOT_ESTABLISHED, sprintf(
                'What this execution has cost so far is not established (%s).', implode(', ', $estimated->because),
            ));
        }
    }

    private function refusal(string $reason, string $message): StrategyConstraintReached
    {
        $this->refusals[] = ['reason' => $reason, 'at' => now()->toIso8601String()];

        Log::warning('Refused engineering work to a strategy execution.', [
            'factory_request_id' => $this->request->id,
            'strategy_execution_id' => $this->id,
            'reason' => $reason,
            'detail' => $message,
        ]);

        return new StrategyConstraintReached($reason, $message);
    }

    /*
    |--------------------------------------------------------------------------
    | What an invocation takes besides the work
    |--------------------------------------------------------------------------
    |
    | Added up from the ceilings those steps already have. The first
    | installation in a container can exceed what is allowed for opening, which
    | is why time is looked at again before anything is submitted.
    |
    */

    private static function openingMs(): int
    {
        return self::seconds('server.startup_timeout', 'readiness.timeout', 'collection.subscription_timeout');
    }

    private static function closingMs(bool $publish): int
    {
        return self::seconds(
            'execution.interruption.deadline',
            'execution.interruption.cleanup_deadline',
            'reconciliation.deadline',
            'server.shutdown_timeout',
            ...($publish ? ['publishing.timeout'] : []),
        ) + max(0, (int) config('factory.opencode.collection.final_drain'));
    }

    private static function minimumWorkMs(): int
    {
        return max(1, (int) config('factory.strategy.minimum_work')) * 1000;
    }

    private static function seconds(string ...$settings): int
    {
        return 1000 * array_sum(array_map(
            fn (string $setting): int => max(1, (int) config('factory.opencode.'.$setting)), $settings,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | The account
    |--------------------------------------------------------------------------
    */

    /**
     * What this execution used, for an operator and never for an API caller.
     *
     * @param  array<int, string>  $unresolved  What could not be established about its engineering work.
     * @return array<string, mixed>
     */
    public function account(array $unresolved): array
    {
        $invocations = $this->invocations();
        ['estimated' => $estimated, 'native_reported' => $native] = $this->expenditure->of($invocations);
        $established = $estimated->value ?? $estimated->atLeast;
        $over = $established === null
            ? null
            : BigDecimal::of($established)->minus($this->constraints->expenditureThreshold);

        return [
            'invocations' => ['admitted' => $invocations->count(), 'ids' => $invocations->modelKeys()],
            'duration_exceeded' => $this->elapsedMs() > $this->constraints->maximumDuration * 1000,
            // Two estimates, and neither is what a provider billed.
            'expenditure' => [
                'currency' => StrategyConstraints::CURRENCY,
                'estimated' => $estimated,
                'native_reported' => $native,
                // Null when none is known of, which an incomplete estimate does not rule out.
                'over_threshold_by' => $over?->isPositive() ? (string) $over->strippedOfTrailingZeros() : null,
            ],
            'refusals' => $this->refusals,
            'unresolved' => $unresolved,
        ];
    }
}
