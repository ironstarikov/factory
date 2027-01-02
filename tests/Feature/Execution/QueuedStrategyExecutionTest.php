<?php

namespace Tests\Feature\Execution;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Enums\StrategyOutcome;
use App\Execution\StrategyConstraintReached;
use App\Execution\StrategyDidNotConclude;
use App\Execution\StrategyExecution;
use App\Execution\StrategyExecutionRefused;
use App\Execution\StrategyResolver;
use App\Execution\StrategyResult;
use App\Execution\StrategyResultNotRecorded;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\FactoryRequest;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InspectsTheDatabaseQueue;
use Tests\Concerns\PreparesWorkspacesForExecution;
use Tests\Doubles\ScriptedStrategy;
use Tests\TestCase;

/**
 * A qualified request taken from the queue to a recorded strategy result.
 *
 * The queue and its worker are real and run inside the test process. Nothing
 * here kills one: {@see QueueWorkerProcessTest} does.
 */
class QueuedStrategyExecutionTest extends TestCase
{
    use InspectsTheDatabaseQueue, PreparesWorkspacesForExecution, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareExecutionWorkspaces();
    }

    protected function tearDown(): void
    {
        $this->discardExecutionWorkspaces();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The lifecycle
    |--------------------------------------------------------------------------
    */

    public function test_a_qualified_request_is_prepared_executed_and_concluded_by_one_job(): void
    {
        $seen = [];
        $level = DB::transactionLevel();
        $strategy = $this->implement(function (FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution) use (&$seen) {
            $seen = [$request->fresh()->status, $workspace->workspaceId(), $execution->id, DB::transactionLevel()];

            return $this->concluded(StrategyOutcome::Completed);
        });
        $request = $this->qualifiedRequest();

        ExecuteFactoryRequest::dispatch($request->id);
        $job = $this->restoreQueuedJob($this->assertQueuedOnce(ExecuteFactoryRequest::class, 'execution'));
        $this->workTheQueue();

        $request->refresh();
        $this->assertSame(1, $strategy->executions);
        $this->assertSame(FactoryRequestStatus::Completed, $request->status);
        $this->assertSame([FactoryRequestStatus::Executing, $job->workspaceId, $job->strategyExecutionId, $level], $seen);
        $this->assertSame($job->workspaceId, $request->workspace_id);
        $this->assertSame($job->strategyExecutionId, $request->strategy_execution_id);
        $this->assertNotSame($job->workspaceId, $job->strategyExecutionId);
        $this->assertSame(14400, $request->strategy_constraints['maximum_duration_seconds']);
        $this->assertSame([], $this->workspaces->released);
        $this->assertNothingFailed();
    }

    public function test_an_objective_that_was_not_satisfied_is_not_a_failed_job(): void
    {
        $this->implement(fn () => $this->concluded(StrategyOutcome::Unsuccessful));

        $this->assertSame(FactoryRequestStatus::Unsuccessful, $this->work($this->qualifiedRequest())->status);
        $this->assertNothingFailed();
    }

    public function test_an_exhausted_allowance_is_an_outcome_and_not_a_failed_job(): void
    {
        $this->implement(fn () => throw new StrategyConstraintReached(StrategyConstraintReached::INVOCATIONS, 'No more.'));

        $request = $this->work($this->qualifiedRequest());

        $this->assertSame(FactoryRequestStatus::Unsuccessful, $request->status);
        $this->assertSame('invocation_limit_reached', $request->strategy_result['termination_reason']);
        $this->assertNothingFailed();
    }

    #[DataProvider('outcomesAnOperatorHasToSee')]
    public function test_an_outcome_an_operator_has_to_see_is_recorded_and_fails_the_job(
        StrategyOutcome $outcome,
        FactoryRequestStatus $status,
    ): void {
        $this->implement(fn () => $this->concluded($outcome));

        $this->assertSame($status, $this->work($this->qualifiedRequest())->status);
        $this->assertFailedOnceWith(StrategyDidNotConclude::class);
    }

    public static function outcomesAnOperatorHasToSee(): array
    {
        return [
            'failed' => [StrategyOutcome::Failed, FactoryRequestStatus::Failed],
            'interrupted' => [StrategyOutcome::Interrupted, FactoryRequestStatus::Interrupted],
        ];
    }

    public function test_what_an_escaped_exception_said_does_not_reach_the_failed_job(): void
    {
        $this->implement(fn () => throw new RuntimeException('token ghp_canary refused'));

        $this->assertSame(FactoryRequestStatus::Failed, $this->work($this->qualifiedRequest())->status);
        $this->assertStringNotContainsString('ghp_canary', $this->assertFailedOnceWith(StrategyDidNotConclude::class));
    }

    /*
    |--------------------------------------------------------------------------
    | Where nothing is executed
    |--------------------------------------------------------------------------
    */

    public function test_a_strategy_without_an_implementation_is_prepared_and_the_reason_is_logged(): void
    {
        Log::spy();
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));

        // The timeouts are a strategy's concern, and none is going to run.
        $request = $this->work(
            $this->qualifiedRequest(QualificationStrategy::ImplementFeature), ['factory.execution.job_timeout' => 5400],
        );

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNull($request->strategy_execution_id);
        $this->assertSame(0, $strategy->executions);
        $this->assertNothingFailed();
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'strategy_not_implemented'
                && $context['strategy'] === 'ImplementFeature',
        )->once();
    }

    public function test_a_feature_is_prepared_and_not_executed_while_that_is_switched_off(): void
    {
        Log::spy();

        $request = $this->work($this->qualifiedRequest(QualificationStrategy::ImplementFeature));

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNull($request->strategy_execution_id);
        $this->assertNothingFailed();
        Log::shouldHaveReceived('info')->withArgs(
            fn (string $message, array $context): bool => ($context['reason'] ?? null) === 'strategy_disabled',
        )->once();

        // Switching it on is for what is prepared from then on.
        $this->assertSame(
            FactoryRequestStatus::Prepared, $this->work($request, ['factory.strategy.implement_feature.mode' => 'local'])->status,
        );
        $this->assertNull($request->strategy_execution_id);
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('unusableFeatureSettings')]
    public function test_a_feature_is_not_even_prepared_under_settings_nobody_can_act_on(array $settings): void
    {
        $request = $this->work($this->qualifiedRequest(QualificationStrategy::ImplementFeature), $settings);

        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertFailedOnceWith(StrategyExecutionRefused::class);
    }

    public static function unusableFeatureSettings(): array
    {
        $mode = 'factory.strategy.implement_feature.mode';
        $corrections = 'factory.strategy.implement_feature.maximum_corrections';

        return [
            'a misspelt mode' => [[$mode => 'pull-request']],
            'no mode' => [[$mode => null]],
            'a negative number of corrections' => [[$mode => 'local', $corrections => '-1']],
            'corrections that are not a number' => [[$mode => 'local', $corrections => 'some']],
            'no number of corrections' => [[$mode => 'local', $corrections => null]],
        ];
    }

    public function test_a_request_already_prepared_is_not_executed_when_its_strategy_gets_an_implementation(): void
    {
        $request = $this->work($this->qualifiedRequest());
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));

        $this->assertSame(FactoryRequestStatus::Prepared, $this->work($request)->status);
        $this->assertSame(0, $strategy->executions);
    }

    public function test_a_failed_preparation_executes_nothing(): void
    {
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));
        $this->workspaces->checkoutFailure = WorkspaceException::gitMissing();

        $request = $this->work($this->qualifiedRequest());

        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertNull($request->strategy_execution_id);
        $this->assertSame(0, $strategy->executions);
        $this->assertFailedOnceWith(WorkspaceException::class);
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('unsafeConfigurations')]
    public function test_a_strategy_is_not_begun_under_configuration_that_could_not_contain_it(array $settings, string $because): void
    {
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));

        $request = $this->work($this->qualifiedRequest(), $settings);

        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
        $this->assertNull($request->execution_received_at);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame(0, $strategy->executions);
        $this->assertStringContainsString($because, $this->assertFailedOnceWith(StrategyExecutionRefused::class));
    }

    public static function unsafeConfigurations(): array
    {
        return [
            'a job timeout below the work' => [['factory.execution.job_timeout' => 5400], 'does not cover what the job contains'],
            'a retry-after below the job' => [['queue.connections.database.retry_after' => 19000], 'handed to a second worker'],
            'an override above the job' => [
                ['factory.strategy.overrides' => ['FixBug' => ['maximum_duration' => 30000]]], 'does not cover what the job contains',
            ],
            'an unusable limit' => [['factory.strategy.limits.maximum_duration' => 'soon'], 'maximum_duration'],
        ];
    }

    public function test_a_job_keeps_the_timeout_it_was_dispatched_with_and_is_judged_by_it(): void
    {
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));
        $request = $this->qualifiedRequest();

        config()->set('factory.execution.job_timeout', 5400);
        ExecuteFactoryRequest::dispatch($request->id);
        config()->set('factory.execution.job_timeout', 19800);
        $this->workTheQueue();

        $this->assertSame(FactoryRequestStatus::Qualified, $request->refresh()->status);
        $this->assertSame(0, $strategy->executions);

        // Dispatched again under the corrected configuration, it runs.
        $this->assertSame(FactoryRequestStatus::Completed, $this->work($request)->status);
    }

    public function test_a_refusal_after_preparation_leaves_the_request_prepared(): void
    {
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));
        $request = $this->qualifiedRequest();
        $this->workspaces->afterProvision = fn () => $request->repository->forceFill(['enabled' => false])->save();

        $this->work($request);

        $this->assertSame(FactoryRequestStatus::Prepared, $request->refresh()->status);
        $this->assertNull($request->strategy_execution_id);
        $this->assertSame(0, $strategy->executions);
        $this->assertFailedOnceWith(StrategyExecutionRefused::class);
    }

    public function test_a_message_from_before_execution_identities_existed_executes_nothing(): void
    {
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));
        $request = $this->qualifiedRequest();
        $serialised = serialize(new ExecuteFactoryRequest($request->id));
        $old = unserialize(preg_replace_callback(
            '/^(O:\d+:"[^"]+":)(\d+)(.*)s:19:"strategyExecutionId";s:26:"[^"]{26}";/s',
            fn (array $part): string => $part[1].($part[2] - 1).$part[3],
            $serialised,
            count: $replaced,
        ));
        $this->assertSame(1, $replaced);

        try {
            app()->call([$old, 'handle']);
        } catch (StrategyExecutionRefused $refusal) {
            $this->assertSame(StrategyExecutionRefused::INVALID_IDENTITY, $refusal->reason);
        }

        $this->assertSame(FactoryRequestStatus::Prepared, $request->refresh()->status);
        $this->assertSame(0, $strategy->executions);
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicates, and callbacks that do not own the work
    |--------------------------------------------------------------------------
    */

    public function test_a_duplicate_delivery_during_or_after_the_strategy_changes_nothing(): void
    {
        $request = $this->qualifiedRequest();
        $job = new ExecuteFactoryRequest($request->id);
        $strategy = $this->implement(function () use ($request, $job) {
            $this->assertDuplicatesChangeNothing($request, $job);

            return $this->concluded(StrategyOutcome::Completed);
        });

        app()->call([$job, 'handle']);

        $this->assertSame(FactoryRequestStatus::Completed, $request->refresh()->status);
        $this->assertDuplicatesChangeNothing($request, $job);
        $this->assertSame(1, $strategy->executions);
        $this->assertCount(1, $this->workspaces->checkouts);
    }

    public function test_a_second_message_for_the_same_request_acquires_nothing(): void
    {
        $strategy = $this->implement(fn () => $this->concluded(StrategyOutcome::Completed));
        $request = $this->qualifiedRequest();

        ExecuteFactoryRequest::dispatch($request->id);
        $this->work($request);

        $this->assertSame(1, $strategy->executions);
        $this->assertCount(1, $this->workspaces->checkouts);
        $this->assertNothingFailed();
    }

    public function test_a_timeout_during_the_strategy_keeps_the_request_executing(): void
    {
        $request = $this->qualifiedRequest();
        $job = new ExecuteFactoryRequest($request->id);
        $during = null;
        $this->implement(function () use ($request, $job, &$during) {
            unserialize(serialize($job))->failed(new TimeoutExceededException('timed out'));
            $during = $request->fresh();

            return $this->concluded(StrategyOutcome::Completed);
        });

        app()->call([$job, 'handle']);

        $this->assertSame(FactoryRequestStatus::Executing, $during->status);
        $this->assertNull($during->execution_failure);
        $this->assertNull($during->strategy_result);
    }

    /*
    |--------------------------------------------------------------------------
    | A result that could not be recorded
    |--------------------------------------------------------------------------
    */

    public function test_a_result_is_not_written_over_whatever_moved_the_request(): void
    {
        $this->implement(function (FactoryRequest $request) {
            FactoryRequest::whereKey($request->id)->update(['status' => FactoryRequestStatus::Interrupted]);

            return $this->concluded(StrategyOutcome::Completed);
        });

        $this->assertSame(FactoryRequestStatus::Interrupted, $this->work($this->qualifiedRequest())->status);
        $this->assertFailedOnceWith(StrategyResultNotRecorded::class);
    }

    public function test_a_write_that_fails_leaves_the_request_executing_and_the_result_in_the_log(): void
    {
        Log::spy();
        $this->implement(function () {
            DB::statement("CREATE TRIGGER refuse_result BEFORE UPDATE ON factory_requests BEGIN SELECT RAISE(ABORT, 'disk full'); END");

            return $this->concluded(StrategyOutcome::Completed);
        });

        $request = $this->work($this->qualifiedRequest());

        $this->assertSame(FactoryRequestStatus::Executing, $request->status);
        $this->assertNull($request->strategy_result);
        // What the database said comes first in the trace, being the cause.
        $this->assertStringContainsString(StrategyResultNotRecorded::class, $this->assertFailedOnceWith('PDOException'));
        Log::shouldHaveReceived('error')->withArgs(
            fn (string $message, array $context = []): bool => ($context['result']['outcome'] ?? null) === 'completed',
        )->once();
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function qualifiedRequest(QualificationStrategy $strategy = QualificationStrategy::FixBug): FactoryRequest
    {
        return FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => $strategy->value,
            'qualification_result' => ['accepted' => true, 'strategy' => $strategy->value, 'reason' => 'One objective.'],
        ]);
    }

    private function implement(Closure $script): ScriptedStrategy
    {
        $this->app->instance(ScriptedStrategy::class, $strategy = new ScriptedStrategy($script));
        $this->app->bind(StrategyResolver::class, fn ($app) => new StrategyResolver($app, [
            QualificationStrategy::FixBug->value => ScriptedStrategy::class,
        ]));

        return $strategy;
    }

    /** @param  array<string, mixed>  $settings */
    private function work(FactoryRequest $request, array $settings = []): FactoryRequest
    {
        config()->set($settings);
        ExecuteFactoryRequest::dispatch($request->id);
        $this->workTheQueue();

        return $request->refresh();
    }

    private function concluded(StrategyOutcome $outcome): StrategyResult
    {
        return new StrategyResult($outcome, 'Done.', 'as_scripted', $outcome === StrategyOutcome::Completed ? ['Checked.'] : []);
    }

    private function assertDuplicatesChangeNothing(FactoryRequest $request, ExecuteFactoryRequest $job): void
    {
        $before = $request->fresh()->getAttributes();

        unserialize(serialize($job))->failed(null);
        app()->call([unserialize(serialize($job)), 'handle']);
        unserialize(serialize($job))->failed(new MaxAttemptsExceededException('again'));

        $this->assertSame($before, $request->fresh()->getAttributes());
    }

    private function assertNothingFailed(): void
    {
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /** @return string The exception the failed job was stored with. */
    private function assertFailedOnceWith(string $exception): string
    {
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $stored = (string) DB::table('failed_jobs')->value('exception');
        $this->assertStringStartsWith($exception, $stored);

        return $stored;
    }
}
