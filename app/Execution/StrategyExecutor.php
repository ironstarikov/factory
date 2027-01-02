<?php

namespace App\Execution;

use App\Enums\FactoryRequestStatus;
use App\Enums\StrategyOutcome;
use App\Models\FactoryRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes the strategy a prepared request was qualified for, once.
 *
 * It decides who may execute and records how it ended. Everything in between is
 * the strategy's. Nothing calls this from the queue yet.
 *
 * There is no retry, no lease and no recovery. A process that dies while the
 * strategy is running leaves the request `executing` with a start time and no
 * result, which is the truth about it and needs a human.
 *
 * Call it outside a database transaction: the claim only protects against a
 * second execution once it has been committed.
 */
class StrategyExecutor
{
    public function __construct(private readonly StrategyResolver $strategies) {}

    /**
     * @throws StrategyExecutionRefused When nothing was executed.
     * @throws StrategyResultNotRecorded When something was, and the request had moved.
     */
    public function execute(FactoryRequest $request): StrategyResult
    {
        // The caller's copy may be older than another attempt's claim.
        $request->refresh();

        $workspace = $request->preparedWorkspace();

        if ($request->status !== FactoryRequestStatus::Prepared
            || $workspace === null
            || ($request->qualification_result['accepted'] ?? null) !== true) {
            throw StrategyExecutionRefused::notEligible($request);
        }

        // Before the claim, so that a strategy which cannot be executed does
        // not use up the only claim the request has.
        $strategy = $this->strategies->resolve($request->strategy);

        $executionId = (string) Str::ulid();

        if (! $request->claimForStrategyExecution($executionId)) {
            throw StrategyExecutionRefused::notClaimed($request);
        }

        Log::info('Claimed a prepared factory request for strategy execution.', [
            'factory_request_id' => $request->id,
            'strategy' => $request->strategy,
            'strategy_execution_id' => $executionId,
        ]);

        $startedAt = hrtime(true);

        try {
            $result = $strategy->execute($request, $workspace);
        } catch (Throwable $exception) {
            try {
                return $this->record($request, $executionId, $this->operationalFailure($exception), $startedAt);
            } finally {
                // The full exception is for the operator; the persisted result
                // names only its type.
                report($exception);
            }
        }

        return $this->record($request, $executionId, $result, $startedAt);
    }

    private function record(
        FactoryRequest $request,
        string $executionId,
        StrategyResult $result,
        int $startedAt,
    ): StrategyResult {
        $durationMs = intdiv(hrtime(true) - $startedAt, 1_000_000);

        if (! $request->recordStrategyResult($executionId, $result, $durationMs)) {
            throw new StrategyResultNotRecorded($request->id, $executionId, $result);
        }

        Log::info('Recorded the outcome of a strategy execution.', [
            'factory_request_id' => $request->id,
            'strategy' => $request->strategy,
            'strategy_execution_id' => $executionId,
            'outcome' => $result->outcome->value,
            'duration_ms' => $durationMs,
        ]);

        return $result;
    }

    /** An escaped exception, without its message: nothing establishes what that quotes. */
    private function operationalFailure(Throwable $exception): StrategyResult
    {
        return new StrategyResult(
            outcome: StrategyOutcome::Failed,
            summary: sprintf('The strategy stopped with a [%s] before it reached a conclusion.', class_basename($exception)),
            terminationReason: 'operational_failure',
        );
    }
}
