<?php

namespace Tests\Feature\Execution;

use App\Enums\EngineeringInvocationState;
use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Enums\StrategyOutcome;
use App\Execution\StrategyExecutionRefused;
use App\Execution\StrategyExecutor;
use App\Execution\StrategyResolver;
use App\Execution\StrategyResult;
use App\Execution\StrategyResultNotRecorded;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\EngineeringInvocation;
use App\Models\FactoryRequest;
use App\Workspaces\PreparedWorkspace;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\PreparesWorkspacesForExecution;
use Tests\Doubles\DeterministicReportStrategy;
use Tests\Doubles\ScriptedStrategy;
use Tests\TestCase;

/**
 * Executing the strategy of a prepared request: who may, how often, and what is
 * recorded about it.
 *
 * The strategies here exist only in the tests. None of them reaches an AI
 * provider, a container or a network.
 */
class StrategyExecutionTest extends TestCase
{
    use PreparesWorkspacesForExecution, RefreshDatabase;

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
    | Resolution
    |--------------------------------------------------------------------------
    */

    public function test_no_recognised_strategy_is_executed_by_default(): void
    {
        foreach (QualificationStrategy::cases() as $strategy) {
            $request = $this->preparedRequest($strategy);

            $this->assertRefused($strategy === QualificationStrategy::ImplementFeature
                ? StrategyExecutionRefused::STRATEGY_DISABLED
                : StrategyExecutionRefused::STRATEGY_NOT_IMPLEMENTED, $request);
        }
    }

    public function test_an_unimplemented_strategy_never_resolves_to_an_implemented_one(): void
    {
        $fixBug = $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest(QualificationStrategy::ImplementFeature);

        $this->assertRefused(StrategyExecutionRefused::STRATEGY_NOT_IMPLEMENTED, $request);

        $this->assertSame(0, $fixBug->executions);
    }

    public function test_an_unrecognised_persisted_strategy_is_refused_as_such(): void
    {
        $request = $this->preparedRequest();
        $request->update(['strategy' => 'DecomposeRequirement']);

        $this->assertRefused(StrategyExecutionRefused::UNRECOGNISED_STRATEGY, $request);
    }

    /*
    |--------------------------------------------------------------------------
    | Eligibility and the claim
    |--------------------------------------------------------------------------
    */

    #[DataProvider('statusesThatMayNotExecute')]
    public function test_only_a_prepared_request_may_begin(FactoryRequestStatus $status): void
    {
        $strategy = $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();
        $request->update(['status' => $status]);

        $this->assertRefused(StrategyExecutionRefused::NOT_ELIGIBLE, $request);

        $this->assertSame(0, $strategy->executions);
    }

    public static function statusesThatMayNotExecute(): array
    {
        return collect(FactoryRequestStatus::cases())
            ->reject(fn (FactoryRequestStatus $status) => $status === FactoryRequestStatus::Prepared)
            ->mapWithKeys(fn (FactoryRequestStatus $status) => [$status->value => [$status]])
            ->all();
    }

    public function test_a_prepared_request_without_a_recorded_environment_is_refused(): void
    {
        $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();
        $request->forceFill(['workspace_environment' => null])->save();

        $this->assertRefused(StrategyExecutionRefused::NOT_ELIGIBLE, $request);
    }

    public function test_a_request_that_was_not_accepted_is_refused(): void
    {
        $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();
        $request->update(['qualification_result' => ['accepted' => false]]);

        $this->assertRefused(StrategyExecutionRefused::NOT_ELIGIBLE, $request);
    }

    public function test_two_attempts_holding_the_same_prepared_request_produce_one_claim(): void
    {
        $request = $this->preparedRequest();
        $first = FactoryRequest::findOrFail($request->id);
        $second = FactoryRequest::findOrFail($request->id);

        $this->assertTrue($first->claimForStrategyExecution($winner = (string) Str::ulid()));
        $this->assertFalse($second->claimForStrategyExecution((string) Str::ulid()));

        $this->assertSame($winner, $request->fresh()->strategy_execution_id);
    }

    public function test_an_attempt_that_loses_the_claim_executes_nothing(): void
    {
        $request = $this->preparedRequest();
        $strategy = new ScriptedStrategy(fn () => $this->completed());

        // Another attempt claims between this one's eligibility check and its
        // own claim; resolution is the step in between.
        $this->app->bind(ScriptedStrategy::class, function () use ($request, $strategy) {
            FactoryRequest::findOrFail($request->id)->claimForStrategyExecution('01JYQ4F6K2M8N0P3R5T7V9W1X3');

            return $strategy;
        });
        $this->register(ScriptedStrategy::class);

        try {
            app(StrategyExecutor::class)->execute($request);
            $this->fail('The losing attempt was not refused.');
        } catch (StrategyExecutionRefused $refusal) {
            $this->assertSame(StrategyExecutionRefused::NOT_CLAIMED, $refusal->reason);
        }

        $this->assertSame(0, $strategy->executions);
        $this->assertSame('01JYQ4F6K2M8N0P3R5T7V9W1X3', $request->fresh()->strategy_execution_id);
        $this->assertSame(FactoryRequestStatus::Executing, $request->fresh()->status);
    }

    public function test_a_request_put_back_to_prepared_by_hand_is_not_executed_again(): void
    {
        $strategy = $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();
        $this->execute($request);
        $request->update(['status' => FactoryRequestStatus::Prepared]);

        $this->assertRefused(StrategyExecutionRefused::NOT_CLAIMED, $request);

        $this->assertSame(1, $strategy->executions);
    }

    public function test_a_duplicate_attempt_with_a_stale_copy_does_not_execute_again(): void
    {
        $strategy = $this->implement(fn () => $this->completed());
        $request = $this->preparedRequest();
        $stale = FactoryRequest::findOrFail($request->id);
        $this->execute($request);

        $this->assertRefused(StrategyExecutionRefused::NOT_ELIGIBLE, $stale);

        $this->assertSame(1, $strategy->executions);
    }

    /*
    |--------------------------------------------------------------------------
    | Outcomes
    |--------------------------------------------------------------------------
    */

    /** An injected collaborator, a report, and no engineering invocation. */
    public function test_a_deterministic_strategy_completes_without_any_invocation(): void
    {
        $this->register(DeterministicReportStrategy::class);
        $request = $this->preparedRequest();
        file_put_contents($request->preparedWorkspace()->repositoryPath().'/NOTES.md', 'notes');

        $returned = $this->execute($request);

        $request = $request->fresh();
        $this->assertSame(FactoryRequestStatus::Completed, $request->status);
        $this->assertSame($returned->toArray(), $request->strategy_result);
        $this->assertStringContainsString('NOTES.md', $request->strategy_result['deliverables']['report']);
        $this->assertSame([], $request->strategy_result['engineering_invocation_ids']);
        $this->assertSame(0, $request->engineeringInvocations()->count());
    }

    public function test_a_code_producing_result_is_persisted_in_full_with_its_timing(): void
    {
        $result = new StrategyResult(
            outcome: StrategyOutcome::Completed,
            summary: 'Sessions now expire on time — vérifié.',
            terminationReason: 'objective_satisfied',
            acceptanceEvidence: [['check' => 'php artisan test', 'passed' => true]],
            deliverables: [['type' => 'branch', 'name' => 'factory/x', 'commit' => str_repeat('a1b2', 10)]],
            limitations: ['Existing sessions keep their old expiry.'],
            unresolvedRequirements: ['The optional audit log entry was not added.'],
            engineeringInvocationIds: ['01JYQ4F6K2M8N0P3R5T7V9W1X3', '01JYQ4F6K2M8N0P3R5T7V9W1X4'],
        );
        $this->implement(function () use ($result) {
            usleep(20_000);
            $this->travel(90)->seconds();

            return $result;
        });
        $this->freezeSecond();
        $request = $this->preparedRequest();

        $this->execute($request);

        $request = $request->fresh();
        $this->assertSame([
            'outcome' => 'completed',
            'summary' => 'Sessions now expire on time — vérifié.',
            'termination_reason' => 'objective_satisfied',
            'acceptance_evidence' => [['check' => 'php artisan test', 'passed' => true]],
            'deliverables' => [['type' => 'branch', 'name' => 'factory/x', 'commit' => str_repeat('a1b2', 10)]],
            'limitations' => ['Existing sessions keep their old expiry.'],
            'unresolved_requirements' => ['The optional audit log entry was not added.'],
            'engineering_invocation_ids' => ['01JYQ4F6K2M8N0P3R5T7V9W1X3', '01JYQ4F6K2M8N0P3R5T7V9W1X4'],
            'diagnostics' => [],
        ], $request->strategy_result);
        $this->assertTrue(Str::isUlid($request->strategy_execution_id));
        $this->assertSame(90, (int) $request->strategy_started_at->diffInSeconds($request->strategy_finished_at));
        $this->assertGreaterThanOrEqual(20, $request->strategy_duration_ms);
        // Measured, not subtracted from timestamps a clock change can move.
        $this->assertLessThan(90_000, $request->strategy_duration_ms);
    }

    #[DataProvider('reportedOutcomes')]
    public function test_an_outcome_the_strategy_reports_becomes_the_requests_status(
        StrategyOutcome $outcome,
        FactoryRequestStatus $status,
    ): void {
        $this->implement(fn () => new StrategyResult($outcome, 'What happened.', 'why_it_stopped'));
        $request = $this->preparedRequest();

        $this->execute($request);

        $this->assertSame($status, $request->fresh()->status);
        $this->assertSame($outcome->value, $request->fresh()->strategy_result['outcome']);
        $this->assertNotNull($request->fresh()->strategy_finished_at);
    }

    public static function reportedOutcomes(): array
    {
        return [
            'unsuccessful' => [StrategyOutcome::Unsuccessful, FactoryRequestStatus::Unsuccessful],
            'failed' => [StrategyOutcome::Failed, FactoryRequestStatus::Failed],
            'interrupted' => [StrategyOutcome::Interrupted, FactoryRequestStatus::Interrupted],
        ];
    }

    public function test_an_escaped_exception_is_recorded_as_an_operational_failure_without_its_message(): void
    {
        Exceptions::fake();
        $this->implement(fn () => throw new RuntimeException('Bearer sk-secret at /var/lib/factory'));
        $request = $this->preparedRequest();

        $returned = $this->execute($request);

        $request = $request->fresh();
        $this->assertSame(StrategyOutcome::Failed, $returned->outcome);
        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertSame('operational_failure', $request->strategy_result['termination_reason']);
        $this->assertStringContainsString('RuntimeException', $request->strategy_result['summary']);
        $this->assertStringNotContainsString('sk-secret', json_encode($request->strategy_result));
        $this->assertStringNotContainsString('/var/lib', json_encode($request->strategy_result));
        // Preparation succeeded, and its failure column keeps saying so.
        $this->assertNull($request->execution_failure);
        Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'sk-secret'));
    }

    public function test_completion_claimed_without_evidence_is_a_failure(): void
    {
        Exceptions::fake();
        $this->implement(fn () => new StrategyResult(StrategyOutcome::Completed, 'Done.', 'done'));
        $request = $this->preparedRequest();

        $this->execute($request);

        $this->assertSame(FactoryRequestStatus::Failed, $request->fresh()->status);
    }

    public function test_an_invalid_byte_in_a_report_does_not_cost_the_result(): void
    {
        $this->implement(fn () => $this->completed(['report' => "broken \xB1 byte"]));
        $request = $this->preparedRequest();

        $this->execute($request);

        $this->assertSame(FactoryRequestStatus::Completed, $request->fresh()->status);
        $this->assertSame("broken \u{FFFD} byte", $request->fresh()->strategy_result['deliverables']['report']);
    }

    /*
    |--------------------------------------------------------------------------
    | Interruption and ownership
    |--------------------------------------------------------------------------
    */

    /**
     * What a process killed mid-strategy leaves behind is whatever was
     * persisted before the strategy got control, so that is where it is read.
     */
    public function test_the_claim_is_observable_before_the_strategy_runs_and_is_not_reclaimable(): void
    {
        $row = null;
        $refusal = null;

        $strategy = $this->implement(function (FactoryRequest $request) use (&$row, &$refusal) {
            $row = DB::table('factory_requests')->where('id', $request->id)->first();

            // A day later nothing has expired.
            $this->travel(1)->days();

            try {
                app(StrategyExecutor::class)->execute(FactoryRequest::findOrFail($request->id));
            } catch (StrategyExecutionRefused $exception) {
                $refusal = $exception->reason;
            }

            return $this->completed();
        });

        $this->execute($this->preparedRequest());

        $this->assertSame('executing', $row->status);
        $this->assertNotNull($row->strategy_execution_id);
        $this->assertNotNull($row->strategy_started_at);
        $this->assertNull($row->strategy_finished_at);
        $this->assertNull($row->strategy_result);
        $this->assertNotNull($row->workspace_path);
        $this->assertSame(StrategyExecutionRefused::NOT_ELIGIBLE, $refusal);
        $this->assertSame(1, $strategy->executions);
    }

    public function test_an_unrelated_attempt_cannot_record_over_the_owner(): void
    {
        $request = $this->preparedRequest();
        $request->claimForStrategyExecution($owner = (string) Str::ulid());

        $this->assertFalse($request->recordStrategyResult((string) Str::ulid(), $this->completed(), 1));
        $this->assertSame(FactoryRequestStatus::Executing, $request->fresh()->status);
        $this->assertNull($request->fresh()->strategy_result);

        $this->assertTrue($request->recordStrategyResult($owner, $this->completed(), 1));
    }

    #[DataProvider('everyOutcome')]
    public function test_a_terminal_outcome_is_never_overwritten_even_by_its_owner(StrategyOutcome $outcome): void
    {
        $request = $this->preparedRequest();
        $request->claimForStrategyExecution($owner = (string) Str::ulid());
        $request->recordStrategyResult($owner, new StrategyResult($outcome, 'First.', 'first', ['evidence']), 1);
        $before = $request->fresh()->getAttributes();

        foreach (StrategyOutcome::cases() as $later) {
            $this->assertFalse($request->recordStrategyResult(
                $owner,
                new StrategyResult($later, 'Second.', 'second', ['evidence']),
                2,
            ));
        }

        $this->assertSame($before, $request->fresh()->getAttributes());
    }

    public static function everyOutcome(): array
    {
        return array_map(
            static fn (StrategyOutcome $outcome) => [$outcome],
            array_column(StrategyOutcome::cases(), null, 'value'),
        );
    }

    public function test_a_result_for_a_request_that_moved_is_reported_and_overwrites_nothing(): void
    {
        $this->implement(function (FactoryRequest $request) {
            DB::table('factory_requests')->where('id', $request->id)->update(['status' => 'interrupted']);

            return $this->completed();
        });
        $request = $this->preparedRequest();

        try {
            $this->execute($request);
            $this->fail('An unrecorded result was not reported.');
        } catch (StrategyResultNotRecorded $exception) {
            $this->assertSame(StrategyOutcome::Completed, $exception->result->outcome);
        }

        $this->assertSame(FactoryRequestStatus::Interrupted, $request->fresh()->status);
        $this->assertNull($request->fresh()->strategy_result);
    }

    /*
    |--------------------------------------------------------------------------
    | What execution preserves
    |--------------------------------------------------------------------------
    */

    public function test_it_preserves_the_submission_workspace_and_invocation_evidence(): void
    {
        $invocation = null;
        $recorded = null;

        $this->implement(function (FactoryRequest $request, PreparedWorkspace $workspace) use (&$invocation, &$recorded) {
            $invocation = $this->resolvedInvocation($request, $workspace);
            $recorded = $invocation->getAttributes();

            return new StrategyResult(
                outcome: StrategyOutcome::Unsuccessful,
                summary: 'The defect could not be reproduced.',
                terminationReason: 'not_reproducible',
                engineeringInvocationIds: [$invocation->id],
            );
        });
        $request = $this->preparedRequest();
        $marker = $request->preparedWorkspace()->repositoryPath().'/evidence.txt';
        file_put_contents($marker, 'kept');
        $before = $request->fresh()->getAttributes();

        $this->execute($request);

        $after = $request->fresh();
        $changed = array_keys(array_diff_assoc($after->getAttributes(), $before));
        $this->assertEqualsCanonicalizing([
            'status',
            'strategy_execution_id',
            'strategy_started_at',
            'strategy_constraints',
            'strategy_resources',
            'strategy_finished_at',
            'strategy_duration_ms',
            'strategy_result',
        ], array_values(array_diff($changed, ['updated_at'])));
        $this->assertSame('Fix the session expiration bug', $after->originalRequest());
        $this->assertSame(['ticket' => ['id' => 42]], $after->originalContext());
        $this->assertSame([$invocation->id], $after->strategy_result['engineering_invocation_ids']);
        $this->assertSame($recorded, $invocation->fresh()->getAttributes());
        $this->assertStringEqualsFile($marker, 'kept');
        $this->assertSame([], $this->workspaces->released);
    }

    public function test_preparing_a_request_still_executes_no_strategy(): void
    {
        $strategy = $this->implement(fn () => $this->completed());
        Queue::fake();

        $request = $this->preparedRequest();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNull($request->strategy_execution_id);
        $this->assertSame(0, $strategy->executions);
        Queue::assertNothingPushed();
    }

    /*
    |--------------------------------------------------------------------------
    | The status endpoint
    |--------------------------------------------------------------------------
    */

    public function test_the_status_endpoint_reports_an_execution_in_progress(): void
    {
        $request = $this->preparedRequest();
        $request->claimForStrategyExecution((string) Str::ulid());

        $response = $this->readStatus($request);

        $response->assertJson([
            'status' => 'executing',
            'strategy_finished_at' => null,
            'strategy_duration_ms' => null,
            'strategy_result' => null,
        ]);
        $this->assertNotNull($response->json('strategy_started_at'));
    }

    public function test_the_status_endpoint_reports_the_result_and_withholds_internal_identities(): void
    {
        $request = $this->preparedRequest();
        $request->claimForStrategyExecution($executionId = (string) Str::ulid());
        $request->recordStrategyResult($executionId, new StrategyResult(
            outcome: StrategyOutcome::Completed,
            summary: 'Investigated.',
            terminationReason: 'cause_established',
            acceptanceEvidence: ['Reproduced twice.'],
            deliverables: ['report' => 'The clock is an hour out.'],
            limitations: ['Only the web guard was examined.'],
            engineeringInvocationIds: ['01JYQ4F6K2M8N0P3R5T7V9W1X3'],
        ), 1234);

        $response = $this->readStatus($request);

        $this->assertSame('completed', $response->json('status'));
        $this->assertSame(1234, $response->json('strategy_duration_ms'));
        $this->assertNotNull($response->json('strategy_finished_at'));
        $this->assertSame([
            'outcome' => 'completed',
            'summary' => 'Investigated.',
            'termination_reason' => 'cause_established',
            'acceptance_evidence' => ['Reproduced twice.'],
            'deliverables' => ['report' => 'The clock is an hour out.'],
            'limitations' => ['Only the web guard was examined.'],
            'unresolved_requirements' => [],
        ], $response->json('strategy_result'));
        $this->assertStringNotContainsString($executionId, $response->getContent());
        $this->assertStringNotContainsString('01JYQ4F6K2M8N0P3R5T7V9W1X3', $response->getContent());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** A request taken through the real preparation job, against the recording Workspace Manager. */
    private function preparedRequest(QualificationStrategy $strategy = QualificationStrategy::FixBug): FactoryRequest
    {
        $request = FactoryRequest::factory()->create([
            'payload' => [
                'request' => 'Fix the session expiration bug',
                'context' => ['ticket' => ['id' => 42]],
            ],
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => $strategy->value,
            'qualification_result' => ['accepted' => true, 'strategy' => $strategy->value, 'reason' => 'One objective.'],
        ]);

        // Prepared and no more: what executes it is the test's own call.
        app()->call([new ExecuteFactoryRequest($request->id), 'handle'], ['strategies' => new StrategyResolver(app(), [])]);

        return $request->refresh();
    }

    /** Make FixBug, and nothing else, executable by the given class. */
    private function register(string $implementation): void
    {
        $this->app->bind(StrategyResolver::class, fn ($app) => new StrategyResolver($app, [
            QualificationStrategy::FixBug->value => $implementation,
        ]));
    }

    private function implement(Closure $script): ScriptedStrategy
    {
        $strategy = new ScriptedStrategy($script);

        $this->app->instance(ScriptedStrategy::class, $strategy);
        $this->register(ScriptedStrategy::class);

        return $strategy;
    }

    private function execute(FactoryRequest $request): StrategyResult
    {
        return app(StrategyExecutor::class)->execute($request);
    }

    /** The attempt is refused for this reason, and the request is exactly as it was. */
    private function assertRefused(string $reason, FactoryRequest $request): void
    {
        $before = FactoryRequest::findOrFail($request->id)->getAttributes();

        try {
            $this->execute($request);
            $this->fail('The execution was not refused.');
        } catch (StrategyExecutionRefused $refusal) {
            $this->assertSame($reason, $refusal->reason);
        }

        $this->assertSame($before, FactoryRequest::findOrFail($request->id)->getAttributes());
    }

    /** @param  array<array-key, mixed>  $deliverables */
    private function completed(array $deliverables = []): StrategyResult
    {
        return new StrategyResult(
            outcome: StrategyOutcome::Completed,
            summary: 'Done.',
            terminationReason: 'objective_satisfied',
            acceptanceEvidence: ['The objective was checked.'],
            deliverables: $deliverables,
        );
    }

    private function resolvedInvocation(FactoryRequest $request, PreparedWorkspace $workspace): EngineeringInvocation
    {
        $invocation = new EngineeringInvocation;

        $invocation->forceFill([
            'factory_request_id' => $request->id,
            'workspace_id' => $workspace->workspaceId(),
            'state' => EngineeringInvocationState::Resolved,
            'agent' => 'factory-primary',
            'provider' => 'example',
            'model' => 'example-model',
            'prompt' => 'Reproduce the defect.',
            'prompt_sha256' => hash('sha256', 'Reproduce the defect.'),
            'prompt_bytes' => 21,
            'native_message_id' => 'msg_strategy0001',
            'owner' => ['host' => 'test', 'pid' => 1, 'started_at' => now()->toIso8601String()],
        ])->save();

        return $invocation->refresh();
    }

    private function readStatus(FactoryRequest $request): TestResponse
    {
        config()->set('factory.intake.token', 'test-token');

        return $this->getJson("/api/factory-requests/{$request->id}", ['Authorization' => 'Bearer test-token'])
            ->assertOk();
    }
}
