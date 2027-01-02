<?php

namespace App\Execution;

use App\Enums\FactoryRequestStatus;
use App\Enums\StrategyOutcome;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeServer;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Executes the strategy a prepared request was qualified for, once.
 *
 * It decides who may execute, under which limits, and records how it ended.
 * Everything in between is the strategy's. The queue reaches it through
 * {@see ExecuteFactoryRequest}, which executes what it has just prepared.
 *
 * How it ended is not the strategy's word alone. Whether its engineering work
 * is accounted for is read from what was recorded about it, and work that is
 * not makes the execution interrupted whatever was returned or thrown.
 *
 * There is no retry, no lease and no recovery. A process that dies while the
 * strategy is running leaves the request `executing` with a start time and no
 * result, which is the truth about it and needs a human. Its workspace stays
 * owned until then.
 *
 * Call it outside a database transaction: the claim only protects against a
 * second execution once it has been committed.
 */
class StrategyExecutor
{
    public function __construct(
        private readonly StrategyResolver $strategies,
        private readonly EngineeringOperation $operation,
        private readonly OpenCodeServer $server,
        private readonly ExecutionHolds $holds,
        private readonly MonotonicClock $clock,
        private readonly Container $container,
    ) {}

    /**
     * @param  string|null  $executionId  A ULID the caller identifies this attempt by. It does not entitle a second attempt to anything.
     *
     * @throws StrategyExecutionRefused When nothing was executed.
     * @throws StrategyResultNotRecorded When something was, and the request had moved.
     */
    public function execute(FactoryRequest $request, ?string $executionId = null): StrategyResult
    {
        if ($executionId !== null && ! Str::isUlid($executionId)) {
            throw StrategyExecutionRefused::invalidIdentity();
        }

        $executionId ??= (string) Str::ulid();

        // The caller's copy may be older than another attempt's claim.
        $expected = $request->workspace_id;
        $request->refresh();

        $workspace = $request->preparedWorkspace();

        if ($request->status !== FactoryRequestStatus::Prepared
            || $workspace === null
            // A caller that prepared one workspace is not given another.
            || ($expected !== null && $expected !== $request->workspace_id)
            || ($request->qualification_result['accepted'] ?? null) !== true) {
            throw StrategyExecutionRefused::notEligible($request);
        }

        // Before the claim, so that a strategy which cannot be executed does
        // not use up the only claim the request has.
        $strategy = $this->strategies->resolve($request->strategy);
        $constraints = StrategyConstraints::for((string) $request->strategy);

        $this->claim($request, $workspace, $executionId, $constraints);

        Log::info('Claimed a prepared factory request for strategy execution.', [
            'factory_request_id' => $request->id,
            'strategy' => $request->strategy,
            'strategy_execution_id' => $executionId,
            'constraints' => $constraints->toArray(),
        ]);

        $execution = new StrategyExecution(
            $executionId, $constraints, $request, $this->operation, $this->container->make(StrategyExpenditure::class), $this->clock,
        );

        try {
            $result = $strategy->execute($request, $workspace, $execution);
        } catch (StrategyConstraintReached $reached) {
            $result = $this->stoppedBy($reached);
        } catch (Throwable $exception) {
            try {
                return $this->record($request, $workspace, $execution, $this->operationalFailure($exception));
            } finally {
                // The full exception is for the operator; the persisted result
                // names only its type.
                report($exception);
            }
        }

        return $this->record($request, $workspace, $execution, $result);
    }

    /**
     * Take the request, and with it the workspace, if nothing else is using it.
     *
     * Holds and server records are files, so they are read under the locks
     * whatever writes them holds. Unresolved invocations are rows, and are
     * checked by the claim itself.
     *
     * @throws StrategyExecutionRefused
     */
    private function claim(
        FactoryRequest $request,
        PreparedWorkspace $workspace,
        string $executionId,
        StrategyConstraints $constraints,
    ): void {
        $notFree = fn (string $because): StrategyExecutionRefused => StrategyExecutionRefused::workspaceNotFree($request, $because);

        // Creating a lock would otherwise create the directory it is in.
        if (! is_dir($workspace->workspace->path)) {
            throw $notFree('it is no longer there');
        }

        try {
            $claimed = WorkspaceOwnership::claiming(
                $workspace,
                dirname($this->server->recordPath($workspace)),
                fn () => $notFree('something else is working in it at this moment'),
                function () use ($request, $workspace, $executionId, $constraints, $notFree): bool {
                    $this->holds->refuse($workspace);

                    if ($this->server->claimed($workspace)) {
                        throw $notFree('it still records an OpenCode server that was not confirmed stopped');
                    }

                    return $request->claimForStrategyExecution($executionId, $constraints);
                },
            );
        } catch (OpenCodeException $e) {
            throw $notFree($e->getMessage());
        }

        if ($claimed) {
            return;
        }

        $active = EngineeringInvocation::activeIn($workspace->workspaceId());

        throw match (true) {
            $active !== null => $notFree(sprintf('engineering invocation [%s] in it is unresolved', $active->getKey())),
            $request->repository?->isAvailableForWork() !== true => StrategyExecutionRefused::repositoryUnavailable($request),
            default => StrategyExecutionRefused::notClaimed($request),
        };
    }

    /**
     * What is not established about the engineering work of an execution that has ended.
     *
     * @return array<int, string>
     */
    private function unresolved(PreparedWorkspace $workspace, StrategyExecution $execution): array
    {
        return array_values(array_unique(array_filter([
            ...$execution->invocations()->map(fn (EngineeringInvocation $invocation): ?string => $invocation->unsettled()),
            EngineeringInvocation::activeIn($workspace->workspaceId()) === null ? null : 'invocation_unresolved',
            $this->holds->held($workspace) ? 'workspace_held' : null,
            $this->server->claimed($workspace) ? 'server_not_confirmed_stopped' : null,
        ])));
    }

    private function record(
        FactoryRequest $request,
        PreparedWorkspace $workspace,
        StrategyExecution $execution,
        StrategyResult $result,
    ): StrategyResult {
        $durationMs = $execution->elapsedMs();
        $unresolved = $this->unresolved($workspace, $execution);
        $account = $execution->account($unresolved);
        $result = $result->withInvocations($account['invocations']['ids']);

        if ($unresolved !== []) {
            $result = $result->asInterrupted();
        }

        $failure = null;

        try {
            $recorded = $request->recordStrategyResult($execution->id, $result, $durationMs, $account);
        } catch (Throwable $exception) {
            $recorded = false;
            $failure = $exception;
        }

        if (! $recorded) {
            // The only place the result still exists once this process ends.
            Log::error('The outcome of a strategy execution could not be recorded.', [
                'factory_request_id' => $request->id,
                'strategy_execution_id' => $execution->id,
                'result' => $result->toArray(),
                'duration_ms' => $durationMs,
                'resources' => $account,
            ]);

            throw new StrategyResultNotRecorded($request->id, $execution->id, $result, $failure);
        }

        Log::info('Recorded the outcome of a strategy execution.', [
            'factory_request_id' => $request->id,
            'strategy' => $request->strategy,
            'strategy_execution_id' => $execution->id,
            'outcome' => $result->outcome->value,
            'termination_reason' => $result->terminationReason,
            'duration_ms' => $durationMs,
            'resources' => $account,
        ]);

        return $result;
    }

    /** A strategy that ran out of something and had nothing to conclude from what it did. */
    private function stoppedBy(StrategyConstraintReached $reached): StrategyResult
    {
        return new StrategyResult(
            outcome: StrategyOutcome::Unsuccessful,
            summary: 'The strategy reached a limit on its execution before the objective was satisfied.',
            terminationReason: $reached->reason,
        );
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
