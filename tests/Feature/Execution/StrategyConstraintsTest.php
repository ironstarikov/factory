<?php

namespace Tests\Feature\Execution;

use App\Enums\EngineeringInvocationState;
use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Enums\StrategyOutcome;
use App\Execution\MonotonicClock;
use App\Execution\StrategyConstraintReached;
use App\Execution\StrategyExecution;
use App\Execution\StrategyExecutionRefused;
use App\Execution\StrategyExecutor;
use App\Execution\StrategyResolver;
use App\Execution\StrategyResult;
use App\Execution\WorkspaceOwnership;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\OpenCode\CollectionOutcome;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\ExecutionHold;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\WorkspaceLock;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\Concerns\PreparesInvocationEvidence;
use Tests\Concerns\PreparesWorkspacesForExecution;
use Tests\Doubles\ScriptedStrategy;
use Tests\Doubles\SteppedClock;
use Tests\Feature\OpenCode\DurableEngineeringInvocationTest;
use Tests\TestCase;

/**
 * What a strategy execution may use, whose workspace it is, and what may be
 * concluded from it.
 *
 * Invocations here are records and evidence, written as a real one would have
 * left them. Performing one under these rules is in {@see DurableEngineeringInvocationTest}.
 */
class StrategyConstraintsTest extends TestCase
{
    use PreparesInvocationEvidence, PreparesWorkspacesForExecution, RefreshDatabase;

    private const EXECUTION = '01JYQ4F6K2M8N0P3R5T7V9W1X3';

    /** Opening, the least work worth beginning and closing, by the default ceilings. */
    private const NEEDED_MS = (60 + 60 + 15 + 60 + 60 + 120 + 60 + 15 + 3) * 1000;

    private SteppedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareExecutionWorkspaces();
        $this->prepareEvidence();
        $this->app->instance(MonotonicClock::class, $this->clock = new SteppedClock);
    }

    protected function tearDown(): void
    {
        $this->discardEvidence();
        $this->discardExecutionWorkspaces();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The policy
    |--------------------------------------------------------------------------
    */

    public function test_the_policy_an_execution_began_under_is_recorded_and_outlives_a_configuration_change(): void
    {
        config()->set('factory.strategy.limits', [
            'maximum_duration' => '7200', 'maximum_invocations' => 5, 'expenditure_threshold' => '2.50',
        ]);
        config()->set('factory.strategy.overrides', [
            'FixBug' => ['maximum_invocations' => 2],
            'ImplementFeature' => ['maximum_invocations' => 9],
        ]);
        $during = null;
        $effective = null;

        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) use (&$during, &$effective) {
            config()->set('factory.strategy.limits.maximum_duration', 1);
            $during = $request->fresh()->strategy_constraints;
            $effective = $execution->remainingMs();

            return $this->completed();
        });

        $this->assertSame([
            'maximum_duration_seconds' => 7200,
            'maximum_invocations' => 2,
            'expenditure_threshold' => '2.50',
            'currency' => 'USD',
            'overridden' => ['maximum_invocations'],
        ], $during);
        $this->assertSame($during, $request->strategy_constraints);
        $this->assertSame(7_200_000, $effective);
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('unusableConfigurations')]
    public function test_an_unusable_limit_is_refused_before_the_claim(array $settings): void
    {
        config()->set($settings);
        $strategy = $this->implement(fn () => $this->completed());

        $this->assertRefused(StrategyExecutionRefused::INVALID_CONSTRAINTS, $this->preparedRequest());

        $this->assertSame(0, $strategy->executions);
    }

    public static function unusableConfigurations(): array
    {
        $limit = fn (string $name, mixed $value): array => [['factory.strategy.limits.'.$name => $value]];

        return [
            'no duration' => $limit('maximum_duration', null),
            'an empty duration' => $limit('maximum_duration', ''),
            'a zero duration' => $limit('maximum_duration', 0),
            'a duration with a unit' => $limit('maximum_duration', '60m'),
            'negative invocations' => $limit('maximum_invocations', -1),
            'fractional invocations' => $limit('maximum_invocations', '2.5'),
            'a zero threshold' => $limit('expenditure_threshold', '0.00'),
            'a negative threshold' => $limit('expenditure_threshold', '-1'),
            'a threshold that lost its decimals' => $limit('expenditure_threshold', 0.1),
            'a threshold in words' => $limit('expenditure_threshold', 'unlimited'),
            'a limit that does not exist' => $limit('maximum_invocation', 3),
            'an unusable override' => [['factory.strategy.overrides' => ['FixBug' => ['maximum_invocations' => 0]]]],
            'a misspelt override' => [['factory.strategy.overrides' => ['FixBug' => ['max_invocations' => 1]]]],
            'an override of no known strategy' => [['factory.strategy.overrides' => ['FixBugs' => ['maximum_invocations' => 1]]]],
            'no limits at all' => [['factory.strategy.limits' => null]],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    */

    public function test_every_admitted_invocation_counts_and_an_administrative_one_does_not(): void
    {
        config()->set('factory.strategy.limits.maximum_invocations', 2);
        $admitted = null;

        $request = $this->executed(function (FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution) use (&$admitted) {
            $this->performed($request, null);
            $this->performed($request, $execution->id, ['state' => EngineeringInvocationState::Failed, 'failure' => 'server_start_failed', ...$this->nothingSubmitted()]);
            $admitted = $execution->admit();
            $this->performed($request, $execution->id, $this->nothingSubmitted());

            $execution->invoke('factory-primary', 'One too many.');
        });

        $this->assertSame(1, $admitted);
        $this->assertSame(FactoryRequestStatus::Unsuccessful, $request->status);
        $this->assertSame(StrategyConstraintReached::INVOCATIONS, $request->strategy_result['termination_reason']);
        $this->assertSame(2, $request->strategy_resources['invocations']['admitted']);
        $this->assertSame([StrategyConstraintReached::INVOCATIONS], array_column($request->strategy_resources['refusals'], 'reason'));
        $this->assertSame(3, $request->engineeringInvocations()->count());
    }

    public function test_an_objective_already_achieved_is_not_undone_by_a_limit(): void
    {
        config()->set('factory.strategy.limits.maximum_invocations', 1);

        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->performed($request, $execution->id, $this->nothingSubmitted());

            try {
                $execution->invoke('factory-primary', 'Polish it.');
            } catch (StrategyConstraintReached) {
                return $this->completed();
            }
        });

        $this->assertSame(FactoryRequestStatus::Completed, $request->status);
        $this->assertSame('objective_satisfied', $request->strategy_result['termination_reason']);
        $this->assertCount(1, $request->strategy_resources['refusals']);
    }

    public function test_an_invocation_needs_time_to_be_prepared_and_stopped_as_well_as_to_work(): void
    {
        config()->set('factory.strategy.limits.maximum_duration', 1000);

        $request = $this->executed(function ($request, $workspace, StrategyExecution $execution) {
            $this->clock->advance(1_000_000 - self::NEEDED_MS);
            $this->assertSame(0, $execution->admit());

            // Publishing has to be concluded too, which takes longer.
            $this->assertNotAdmitted(StrategyConstraintReached::DURATION, fn () => $execution->admit(publish: true));

            $this->clock->advance(1);
            $execution->invoke('factory-primary', 'Too late.');
        });

        $this->assertSame(FactoryRequestStatus::Unsuccessful, $request->status);
        $this->assertSame(StrategyConstraintReached::DURATION, $request->strategy_result['termination_reason']);
        $this->assertSame(1_000_001 - self::NEEDED_MS, $request->strategy_duration_ms);
    }

    public function test_a_deadline_is_shortened_to_what_is_left_and_never_lengthened(): void
    {
        config()->set('factory.strategy.limits.maximum_duration', 1000);

        $this->executed(function ($request, $workspace, StrategyExecution $execution) {
            // 1 000 s less the 258 s that ending an invocation may take.
            $this->assertSame(742_000, $execution->deadlineMs(null, false));
            $this->assertSame(742_000, $execution->deadlineMs(900_000, false));
            $this->assertSame(622_000, $execution->deadlineMs(900_000, true));
            $this->assertSame(5_000, $execution->deadlineMs(5_000, false));

            $this->clock->advance(2_000_000);
            $this->assertFalse($execution->permitsSubmission(false));
            $this->assertSame(1, $execution->deadlineMs(null, false));

            return $this->completed();
        });
    }

    public function test_a_strategy_that_outlasts_its_duration_keeps_its_outcome_and_is_recorded_as_having_done_so(): void
    {
        $request = $this->executed(function () {
            $this->clock->advance(14_400_001);

            return $this->completed();
        });

        $this->assertSame(FactoryRequestStatus::Completed, $request->status);
        $this->assertTrue($request->strategy_resources['duration_exceeded']);
    }

    /*
    |--------------------------------------------------------------------------
    | Expenditure
    |--------------------------------------------------------------------------
    */

    public function test_estimates_are_added_up_exactly_and_reaching_the_threshold_ends_admission(): void
    {
        config()->set('factory.strategy.limits.expenditure_threshold', '0.3');

        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->assertSame(0, $execution->admit());

            $this->spent($request, $execution->id, 100_000);
            $this->assertSame(1, $execution->admit());

            // 0.1 and 0.2, which as binary fractions add up to more than 0.3.
            $this->spent($request, $execution->id, 200_000);
            $execution->invoke('factory-primary', 'More.');
        });

        $this->assertSame(FactoryRequestStatus::Unsuccessful, $request->status);
        $this->assertSame(StrategyConstraintReached::EXPENDITURE, $request->strategy_result['termination_reason']);
        $expenditure = $request->strategy_resources['expenditure'];
        $this->assertSame(['known', '0.3', 'USD'], [$expenditure['estimated']['state'], $expenditure['estimated']['value'], $expenditure['currency']]);
        // Reached, and not passed.
        $this->assertNull($expenditure['over_threshold_by']);
    }

    public function test_a_known_overrun_is_recorded_and_changes_no_outcome(): void
    {
        config()->set('factory.strategy.limits.expenditure_threshold', '0.25');

        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->spent($request, $execution->id, 1_000_000, reported: 0.9);

            return $this->completed();
        });

        $this->assertSame(FactoryRequestStatus::Completed, $request->status);
        $expenditure = $request->strategy_resources['expenditure'];
        $this->assertSame('0.75', $expenditure['over_threshold_by']);
        $this->assertSame('1', $expenditure['estimated']['value']);
        $this->assertSame('0.9', $expenditure['native_reported']['value']);
    }

    public function test_an_expenditure_that_is_not_wholly_known_admits_nothing_further(): void
    {
        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->spent($request, $execution->id, 100_000);
            // Events were lost, so a retried attempt may have gone unseen.
            $this->spent($request, $execution->id, 200_000, collection: CollectionOutcome::INCOMPLETE);
            $execution->invoke('factory-primary', 'More.');
        });

        $this->assertSame(FactoryRequestStatus::Unsuccessful, $request->status);
        $this->assertSame(StrategyConstraintReached::EXPENDITURE_NOT_ESTABLISHED, $request->strategy_result['termination_reason']);
        $estimated = $request->strategy_resources['expenditure']['estimated'];
        $this->assertSame(['partial', null, '0.3'], [$estimated['state'], $estimated['value'], $estimated['at_least']]);
        $this->assertSame(['retries_not_observable'], $estimated['because']);
    }

    public function test_an_unpriced_model_is_unknown_and_what_is_known_can_still_reach_the_threshold(): void
    {
        config()->set('factory.strategy.limits.expenditure_threshold', '0.3');

        $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->spent($request, $execution->id, 100_000, model: 'unpriced');
            $this->assertNotAdmitted(StrategyConstraintReached::EXPENDITURE_NOT_ESTABLISHED, fn () => $execution->admit());

            $estimated = $execution->account([])['expenditure']['estimated'];
            $this->assertSame(['unavailable', null, null], [$estimated->state, $estimated->value, $estimated->atLeast]);

            $this->spent($request, $execution->id, 400_000);
            $this->assertNotAdmitted(StrategyConstraintReached::EXPENDITURE, fn () => $execution->admit());

            return $this->completed();
        });
    }

    public function test_a_continued_session_is_charged_once_and_what_it_hides_stops_further_work(): void
    {
        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->spent($request, $execution->id, 100_000);
            // The session's own running total is now 300 000 tokens.
            $this->spent($request, $execution->id, 200_000, history: 100_000);

            // The runtime's total can no longer be divided, so a title or a
            // compaction in the continuation cannot be ruled out.
            $execution->invoke('factory-primary', 'A third time.', sessionId: self::ROOT);
        });

        $estimated = $request->strategy_resources['expenditure']['estimated'];
        $this->assertSame(['partial', '0.3'], [$estimated['state'], $estimated['at_least']]);
        $this->assertSame(['usage_outside_steps_unknown'], $estimated['because']);
        $this->assertSame(StrategyConstraintReached::EXPENDITURE_NOT_ESTABLISHED, $request->strategy_result['termination_reason']);
    }

    /*
    |--------------------------------------------------------------------------
    | Uncertain execution
    |--------------------------------------------------------------------------
    */

    /** @param  array<string, mixed>  $left */
    #[DataProvider('unsettledInvocations')]
    public function test_engineering_work_that_is_not_accounted_for_prevents_completion(string $because, array $left): void
    {
        $invocation = null;

        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) use (&$invocation, $left) {
            $invocation = $this->performed($request, $execution->id, $left);
            $this->assertNotAdmitted(StrategyConstraintReached::UNRESOLVED, fn () => $execution->admit());

            return $this->completed(['branch' => 'factory/x']);
        });

        $this->assertSame(FactoryRequestStatus::Interrupted, $request->status);
        $this->assertSame('interrupted', $request->strategy_result['outcome']);
        $this->assertSame('engineering_unresolved', $request->strategy_result['termination_reason']);
        $this->assertContains($because, $request->strategy_resources['unresolved']);
        // What it reported is still there, and says what it had concluded.
        $this->assertSame(['branch' => 'factory/x'], $request->strategy_result['deliverables']);
        $this->assertSame(['The objective was checked.'], $request->strategy_result['acceptance_evidence']);
        $this->assertStringContainsString('[completed]', $request->strategy_result['limitations'][0]);
        $this->assertSame([$invocation->id], $request->strategy_result['engineering_invocation_ids']);
        $this->assertSame($invocation->getAttributes(), $invocation->fresh()->getAttributes());
    }

    public static function unsettledInvocations(): array
    {
        return [
            'its process never came back' => ['invocation_unresolved', ['state' => EngineeringInvocationState::Executing]],
            'an operator abandoned it' => ['invocation_abandoned', ['state' => EngineeringInvocationState::Abandoned]],
            'its server was not confirmed stopped' => ['shutdown_not_confirmed', ['shutdown_confirmed' => false]],
            'its launch was never resolved' => ['shutdown_not_confirmed', [
                'server_started_at' => null, 'shutdown_confirmed' => false, 'shutdown_at' => '2027-01-01 00:00:00',
                'submission_intended_at' => null, 'submission_outcome' => null, 'execution' => null,
            ]],
            'nobody knows whether it was submitted' => ['submission_uncertain', ['submission_outcome' => 'uncertain', 'execution' => null]],
            'it was submitted and never observed' => ['execution_not_established_stopped', ['execution' => null]],
            'it could not be interrupted' => ['execution_not_established_stopped', [
                'execution' => ['may_still_be_running' => false], 'interruption' => ['may_still_be_running' => true],
            ]],
            'its credential is unaccounted for and no hold says so' => ['credential_unaccounted_for', [
                'publishing' => true, 'publication' => ['state' => 'published', 'credential_residue' => ['state' => 'uncertain']],
            ]],
        ];
    }

    public function test_an_invocation_that_was_seen_to_fail_or_be_stopped_is_settled(): void
    {
        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->performed($request, $execution->id, ['execution_state' => 'failed']);
            $this->performed($request, $execution->id, [
                'execution_state' => 'timeout', 'execution' => ['may_still_be_running' => true],
                'interruption_state' => 'interrupted', 'interruption' => ['may_still_be_running' => false],
            ]);

            return $this->completed();
        });

        $this->assertSame(FactoryRequestStatus::Completed, $request->status);
        $this->assertSame([], $request->strategy_resources['unresolved']);
    }

    public function test_an_exception_over_unresolved_work_is_an_interruption_and_over_settled_work_a_failure(): void
    {
        Exceptions::fake();

        foreach ([[FactoryRequestStatus::Interrupted, EngineeringInvocationState::Submitting], [FactoryRequestStatus::Failed, EngineeringInvocationState::Resolved]] as [$expected, $state]) {
            $invocation = null;

            $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) use (&$invocation, $state) {
                $invocation = $this->performed($request, $execution->id, ['state' => $state]);

                throw new RuntimeException('sk-secret');
            });

            $this->assertSame($expected, $request->status);
            $this->assertStringContainsString('RuntimeException', $request->strategy_result['summary']);
            $this->assertStringNotContainsString('sk-secret', json_encode($request->getAttributes()));
            // The strategy never got to name it.
            $this->assertSame([$invocation->id], $request->strategy_result['engineering_invocation_ids']);
        }

        Exceptions::assertReportedCount(2);
    }

    public function test_a_limit_reached_over_a_held_workspace_is_an_interruption(): void
    {
        config()->set('factory.strategy.limits.maximum_invocations', 1);

        $request = $this->executed(function (FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution) {
            $this->performed($request, $execution->id);

            try {
                $execution->admit();
            } finally {
                $this->hold($workspace);
            }
        });

        $this->assertSame(FactoryRequestStatus::Interrupted, $request->status);
        $this->assertSame(['workspace_held'], $request->strategy_resources['unresolved']);
        $this->assertTrue(app(ExecutionHolds::class)->held($request->preparedWorkspace()));
    }

    public function test_a_server_nobody_confirmed_stopped_is_an_interruption_without_any_invocation(): void
    {
        $request = $this->executed(function ($request, PreparedWorkspace $workspace) {
            $this->claimServer($workspace);

            return $this->completed();
        });

        $this->assertSame(FactoryRequestStatus::Interrupted, $request->status);
        $this->assertSame(['server_not_confirmed_stopped'], $request->strategy_resources['unresolved']);
    }

    /*
    |--------------------------------------------------------------------------
    | Beginning
    |--------------------------------------------------------------------------
    */

    #[DataProvider('occupiedWorkspaces')]
    public function test_a_workspace_that_is_not_free_is_not_given_to_a_strategy(string $occupied): void
    {
        $strategy = $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();
        $workspace = $request->preparedWorkspace();
        $refused = fn () => $this->assertRefused(StrategyExecutionRefused::WORKSPACE_NOT_FREE, $request);
        $refusedWhileLocked = fn (string $directory) => WorkspaceLock::hold(
            $workspace->workspace->path.'/'.$directory, fn () => new RuntimeException, $refused,
        );

        match ($occupied) {
            'invocation' => $this->performed($request, null, ['state' => EngineeringInvocationState::Created]),
            'hold' => $this->hold($workspace),
            'server' => $this->claimServer($workspace),
            'removed' => File::deleteDirectory($workspace->workspace->path),
            'working' => $refusedWhileLocked('opencode'),
            'releasing' => $refusedWhileLocked('ownership'),
        };

        // A lock is only in the way while it is held.
        if (! in_array($occupied, ['working', 'releasing'], true)) {
            $refused();
        }

        $this->assertSame(0, $strategy->executions);
    }

    public static function occupiedWorkspaces(): array
    {
        return array_map(fn (string $case): array => [$case], [
            'an unresolved invocation' => 'invocation',
            'a hold' => 'hold',
            'a recorded server' => 'server',
            'a workspace that was removed' => 'removed',
            'an installation or a start in progress' => 'working',
            'a release in progress' => 'releasing',
        ]);
    }

    public function test_a_repository_withdrawn_before_it_began_refuses_it_and_one_withdrawn_during_it_does_not_stop_it(): void
    {
        $strategy = $this->implement(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $request->repository->applyAdministrativeChange(['enabled' => false]);
            $execution->admit();

            return $this->completed();
        });
        $request = $this->preparedRequest();
        $request->repository->applyAdministrativeChange(['enabled' => false]);

        $this->assertRefused(StrategyExecutionRefused::REPOSITORY_UNAVAILABLE, $request);
        $this->assertSame(0, $strategy->executions);

        $request->repository->applyAdministrativeChange(['enabled' => true]);
        app(StrategyExecutor::class)->execute($request);

        $this->assertSame(FactoryRequestStatus::Completed, $request->fresh()->status);
    }

    public function test_a_caller_may_name_the_execution_and_gains_nothing_by_repeating_it(): void
    {
        $strategy = $this->implement(fn () => $this->completed());
        $executor = app(StrategyExecutor::class);
        $request = $this->preparedRequest();

        $this->assertRefused(StrategyExecutionRefused::INVALID_IDENTITY, $request, 'job-42');

        $executor->execute($request, self::EXECUTION);
        $this->assertSame(self::EXECUTION, $request->fresh()->strategy_execution_id);

        // Redelivered for the same request, and misused for another.
        $this->assertRefused(StrategyExecutionRefused::NOT_ELIGIBLE, $request, self::EXECUTION);
        $this->assertRefused(StrategyExecutionRefused::NOT_CLAIMED, $this->preparedRequest(), self::EXECUTION);

        $this->assertSame(1, $strategy->executions);
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership
    |--------------------------------------------------------------------------
    */

    public function test_a_record_is_only_opened_by_whoever_owns_the_workspace_when_it_is_written(): void
    {
        $request = $this->preparedRequest();
        $stale = FactoryRequest::findOrFail($request->id);
        $request->claimForStrategyExecution(self::EXECUTION);

        // Each of these passed its checks before something else happened.
        $this->assertOpenRefused('workspace_owned_by_strategy', $stale, null);
        $this->assertOpenRefused('strategy_execution_not_current', $stale, (string) Str::ulid());
        $this->performed($request, self::EXECUTION);
        $this->assertOpenRefused('strategy_admission_overtaken', $stale, self::EXECUTION, alreadyAdmitted: 0);

        $opened = $this->open($stale, self::EXECUTION, alreadyAdmitted: 1);
        $this->assertSame(self::EXECUTION, $opened->strategy_execution_id);
        $opened->resolve();

        // An execution somebody ended does not go on invoking.
        $request->update(['status' => FactoryRequestStatus::Interrupted]);
        $this->assertOpenRefused('strategy_execution_not_current', $stale, self::EXECUTION, alreadyAdmitted: 2);

        // And its workspace is an administrator's again.
        $this->assertNull($this->open($stale, null)->strategy_execution_id);
    }

    public function test_an_invocation_opened_first_makes_the_claim_lose(): void
    {
        $request = $this->preparedRequest();
        $this->open($request, null);

        $this->assertFalse($request->claimForStrategyExecution(self::EXECUTION));
        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
    }

    public function test_a_workspace_is_not_released_or_deleted_while_a_strategy_owns_it_even_if_its_process_is_gone(): void
    {
        $request = $this->preparedRequest();
        $request->claimForStrategyExecution(self::EXECUTION);
        $this->travel(30)->days();

        $manager = (new ReflectionClass(WorkspaceManager::class))->newInstanceWithoutConstructor();

        foreach (['release', 'discard'] as $operation) {
            try {
                $manager->{$operation}($request->workspace_id);
                $this->fail(sprintf('[%s] was performed on an owned workspace.', $operation));
            } catch (WorkspaceException $exception) {
                $this->assertSame('owned_by_strategy', $exception->type);
            }
        }

        $this->assertDirectoryExists($request->workspace_path);

        $request->update(['status' => FactoryRequestStatus::Interrupted]);
        $manager->discard($request->workspace_id);
        $this->assertDirectoryDoesNotExist($request->workspace_path);
    }

    public function test_a_strategy_cannot_begin_while_its_workspace_is_being_released(): void
    {
        $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();

        WorkspaceOwnership::whenReleased($request->workspace_id, fn () => $this->assertRefused(
            StrategyExecutionRefused::WORKSPACE_NOT_FREE, $request,
        ));

        app(StrategyExecutor::class)->execute($request);
        $this->assertSame(FactoryRequestStatus::Completed, $request->fresh()->status);
    }

    /*
    |--------------------------------------------------------------------------
    | The mechanism
    |--------------------------------------------------------------------------
    */

    public function test_everything_an_invocation_may_be_asked_for_reaches_the_operation(): void
    {
        $operation = Mockery::mock(EngineeringOperation::class);
        $this->app->instance(EngineeringOperation::class, $operation);

        $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) use ($operation) {
            $operation->shouldReceive('invoke')->once()->withArgs(fn (...$given): bool => $given === [
                $request, 'agent', 'prompt', 'provider/model', 'high', 'ses_1', 5000, true, 'strategy' => $execution,
            ] || array_values($given) === [
                $request, 'agent', 'prompt', 'provider/model', 'high', 'ses_1', 5000, true, $execution,
            ])->andThrow(new RuntimeException('asked'));

            try {
                $execution->invoke('agent', 'prompt', 'provider/model', 'high', 'ses_1', 5000, publish: true);
                $this->fail('The operation was not asked.');
            } catch (RuntimeException $exception) {
                $this->assertSame('asked', $exception->getMessage());
            }

            return $this->completed();
        });
    }

    public function test_the_status_endpoint_says_nothing_about_limits_or_internal_identities(): void
    {
        config()->set('factory.intake.token', 'test-token');

        $request = $this->executed(function (FactoryRequest $request, $workspace, StrategyExecution $execution) {
            $this->performed($request, $execution->id, ['shutdown_confirmed' => false]);

            return $this->completed();
        });

        $response = $this->getJson("/api/factory-requests/{$request->id}", ['Authorization' => 'Bearer test-token'])->assertOk();

        $this->assertSame('interrupted', $response->json('status'));
        $this->assertArrayNotHasKey('strategy_constraints', $response->json());
        $this->assertArrayNotHasKey('strategy_resources', $response->json());

        foreach ([$request->strategy_execution_id, ...$request->strategy_resources['invocations']['ids'], 'shutdown_not_confirmed', 'threshold', $request->workspace_path] as $internal) {
            $this->assertStringNotContainsString($internal, $response->getContent());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function executed(Closure $script): FactoryRequest
    {
        $this->implement($script);
        $request = $this->preparedRequest();
        app(StrategyExecutor::class)->execute($request);

        return $request->fresh();
    }

    private function implement(Closure $script): ScriptedStrategy
    {
        $this->app->instance(ScriptedStrategy::class, $strategy = new ScriptedStrategy($script));
        $this->app->bind(StrategyResolver::class, fn ($app) => new StrategyResolver($app, [
            QualificationStrategy::FixBug->value => ScriptedStrategy::class,
        ]));

        return $strategy;
    }

    private function preparedRequest(): FactoryRequest
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value, 'reason' => 'One objective.'],
        ]);

        // Prepared and no more: what executes it is the test's own call.
        app()->call([new ExecuteFactoryRequest($request->id), 'handle'], ['strategies' => new StrategyResolver(app(), [])]);

        return $request->refresh();
    }

    /** @param  array<array-key, mixed>  $deliverables */
    private function completed(array $deliverables = []): StrategyResult
    {
        return new StrategyResult(
            StrategyOutcome::Completed, 'Done.', 'objective_satisfied', ['The objective was checked.'], $deliverables,
        );
    }

    /**
     * The record of an invocation that went well, except where told otherwise.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function performed(FactoryRequest $request, ?string $execution, array $attributes = []): EngineeringInvocation
    {
        $state = $attributes['state'] ?? EngineeringInvocationState::Resolved;

        return $this->invocation($attributes + [
            'id' => strtolower((string) Str::ulid()),
            'factory_request_id' => $request->id,
            'strategy_execution_id' => $execution,
            'workspace_id' => $request->workspace_id,
            'active_workspace_id' => $state->resolved() ? null : $request->workspace_id,
            'shutdown_confirmed' => true,
            'execution' => ['may_still_be_running' => false],
        ])->refresh();
    }

    /** @return array<string, null> */
    private function nothingSubmitted(): array
    {
        return ['submission_intended_at' => null, 'submitted_at' => null, 'submission_outcome' => null, 'execution' => null];
    }

    /**
     * An invocation with evidence of one model step, at one dollar per million input tokens.
     *
     * @param  int|null  $history  What an earlier invocation of the same session had already used.
     */
    private function spent(
        FactoryRequest $request,
        string $execution,
        int $tokens,
        string $model = 'primary',
        ?float $reported = null,
        ?int $history = null,
        string $collection = CollectionOutcome::COMPLETE,
    ): EngineeringInvocation {
        $cost = $reported ?? $tokens / 1_000_000;
        $this->evidenceFor($id = strtolower((string) Str::ulid()));
        $this->persistedSession(self::ROOT, null, $tokens + (int) $history, [
            $this->step('msg_'.substr($id, -8), 1010, 1030, 'factory-primary', $model, null, [
                'cost' => $cost,
                'tokens' => ['input' => $tokens, 'output' => 0, 'reasoning' => 0, 'cache' => ['read' => 0, 'write' => 0]],
            ]),
        ], from: $history === null ? null : 1005, others: [0, 0, 0, 0], overrides: ['cost' => $cost + (int) $history / 1_000_000]);

        return $this->reconciled([
            'id' => $id,
            'factory_request_id' => $request->id,
            'strategy_execution_id' => $execution,
            'workspace_id' => $request->workspace_id,
            'continued_session' => $history !== null,
            'shutdown_confirmed' => true,
            'execution' => ['may_still_be_running' => false],
            'configuration_snapshot' => ['pricing' => [
                'currency' => 'USD', 'per_tokens' => 1_000_000,
                'models' => ['sim' => [
                    'primary' => ['cost' => [['input' => 1, 'output' => 2]], 'supported' => true],
                    'unpriced' => ['cost' => [], 'supported' => true],
                ]],
                'internal_models' => ['title' => null, 'compaction' => null],
            ]],
        ], $collection);
    }

    private function open(FactoryRequest $request, ?string $execution, int $alreadyAdmitted = 0): EngineeringInvocation
    {
        $selection = (new ReflectionClass(EngineeringSelection::class))->newInstanceWithoutConstructor();
        (function (): void {
            $this->agent = 'factory-primary';
            $this->provider = 'sim';
            $this->model = 'primary';
            $this->variant = null;
            $this->explicitModel = false;
        })->call($selection);

        return EngineeringInvocation::open(
            $request, $request->preparedWorkspace(), $selection, 'Do it.', 'msg_x',
            strategyExecutionId: $execution, alreadyAdmitted: $alreadyAdmitted,
        );
    }

    private function assertOpenRefused(string $type, FactoryRequest $request, ?string $execution, int $alreadyAdmitted = 0): void
    {
        $before = EngineeringInvocation::query()->count();

        try {
            $this->open($request, $execution, $alreadyAdmitted);
            $this->fail(sprintf('The record was opened, and should have been refused as [%s].', $type));
        } catch (OpenCodeException $exception) {
            $this->assertSame($type, $exception->type);
        }

        $this->assertSame($before, EngineeringInvocation::query()->count());
    }

    private function assertNotAdmitted(string $reason, Closure $admission): void
    {
        try {
            $admission();
            $this->fail('The invocation was admitted.');
        } catch (StrategyConstraintReached $reached) {
            $this->assertSame($reason, $reached->reason);
        }
    }

    private function assertRefused(string $reason, FactoryRequest $request, ?string $execution = null): void
    {
        $before = (array) DB::table('factory_requests')->find($request->id);

        try {
            app(StrategyExecutor::class)->execute($request, $execution);
            $this->fail('The execution was not refused.');
        } catch (StrategyExecutionRefused $refusal) {
            $this->assertSame($reason, $refusal->reason);
        }

        $this->assertSame($before, (array) DB::table('factory_requests')->find($request->id));
    }

    private function hold(PreparedWorkspace $workspace): void
    {
        app(ExecutionHolds::class)->place($workspace, new ExecutionHold(
            $workspace->workspaceId(), $workspace->containerId, 'an interruption established nothing', 'uncertain',
        ));
    }

    private function claimServer(PreparedWorkspace $workspace): void
    {
        $path = app(OpenCodeServer::class)->recordPath($workspace);
        is_dir(dirname($path)) || mkdir(dirname($path), 0o700, true);
        file_put_contents($path, '{}');
    }
}
