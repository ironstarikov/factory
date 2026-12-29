<?php

namespace Tests\Feature\Pipeline;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Jobs\ExecuteFactoryRequest;
use App\Jobs\QualifyFactoryRequest;
use App\Jobs\RecordIncomingFactoryRequest;
use App\Models\FactoryRequest;
use App\Qualification\RequestQualificationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InspectsTheDatabaseQueue;
use Tests\Concerns\PreparesWorkspacesForExecution;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

/**
 * The pipeline end to end, over the real database queue.
 *
 * A submission arrives, is recorded, is qualified on a worker, is handed to
 * execution on its own queue, acquires a development environment, and the
 * status endpoint reports what happened — with the provider faked, the
 * Workspace Manager stood in for, and nothing but Laravel's own queue in
 * between.
 */
class PipelineTest extends TestCase
{
    use InspectsTheDatabaseQueue, PreparesWorkspacesForExecution, RefreshDatabase, TargetsARepository;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('factory.intake.token', 'test-token');

        $this->prepareExecutionWorkspaces();
    }

    protected function tearDown(): void
    {
        $this->discardExecutionWorkspaces();

        parent::tearDown();
    }

    public function test_an_http_submission_is_recorded_and_its_qualification_queued(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $response = $this->submit([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ])->assertCreated();

        // Qualification happens on a worker, never inside the HTTP request: the
        // caller is answered with a recorded request and no decision.
        $response->assertJsonPath('status', FactoryRequestStatus::Received->value);
        RequestQualificationAgent::assertNeverPrompted();

        $recorded = FactoryRequest::sole();
        $this->assertSame(FactoryRequestStatus::Received, $recorded->status);
        $this->assertNull($recorded->execution_received_at);

        $row = $this->assertQueuedOnce(QualifyFactoryRequest::class, 'default');

        $job = $this->restoreQueuedJob($row);
        $this->assertInstanceOf(QualifyFactoryRequest::class, $job);
        $this->assertSame($recorded->id, $job->factoryRequestId);

        // The identifier is all it carries: no payload, no context, no strategy.
        $this->assertStringNotContainsString('session expiration', (string) $row->payload);
        $this->assertStringNotContainsString('my-application', (string) $row->payload);
    }

    public function test_the_whole_pipeline_runs_on_workers_and_is_reported_by_the_status_api(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $id = $this->submit(['request' => 'Fix the session expiration bug'])->assertCreated()->json('id');

        $this->workTheQueue();

        $request = FactoryRequest::sole();

        // Prepared: the request has a development environment. It does not
        // have an answer to the question it asked — no strategy has run.
        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertSame(QualificationStrategy::FixBug->value, $request->strategy);
        $this->assertNotNull($request->execution_received_at);
        $this->assertNotNull($request->workspace_prepared_at);
        RequestQualificationAgent::assertPromptedTimes(1);

        // One workspace, acquired from the persisted association at the
        // effective reference settled at admission.
        $this->assertSame([[
            'repository_id' => $this->registeredRepository()->id,
            'reference' => 'main',
            'workspace_id' => $request->workspace_id,
        ]], $this->workspaces->checkouts);
        $this->assertSame([$request->workspace_id], $this->workspaces->provisioned);

        // Both handovers were consumed and nothing is left behind them.
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $this->read($id)->assertOk()->assertJson([
            'id' => $id,
            'repository_id' => $this->registeredRepository()->id,
            'target_ref' => 'main',
            'status' => 'prepared',
            'strategy' => 'FixBug',
            'qualification_result' => ['accepted' => true, 'strategy' => 'FixBug'],
            'workspace_id' => $request->workspace_id,
            'source_commit' => $request->source_commit,
            'working_branch' => 'factory/'.$request->workspace_id,
            'execution_received_at' => $request->execution_received_at->toIso8601String(),
            'workspace_prepared_at' => $request->workspace_prepared_at->toIso8601String(),
            'execution_failure' => null,
        ]);
    }

    /**
     * Execution has a queue of its own, and a worker that is not listening on
     * it leaves the handover committed and unconsumed.
     *
     * That is the documented quiet failure mode, and it is quiet in exactly
     * one direction: the request stays `qualified`, the job stays in the
     * table, and nothing acquires a workspace behind anyone's back.
     */
    public function test_the_execution_handover_waits_for_a_worker_on_the_execution_queue(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $this->submit(['request' => 'Fix the session expiration bug'])->assertCreated();

        $this->workTheQueue('default');

        $request = FactoryRequest::sole();

        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
        $this->assertNull($request->workspace_id);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame('execution', $this->assertQueuedOnce(ExecuteFactoryRequest::class)->queue);

        // And it is still there to be consumed once a worker turns up.
        $this->workTheQueue();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->refresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_queued_submission_follows_the_same_pipeline(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        RecordIncomingFactoryRequest::dispatch($this->targeted(['request' => 'Fix the session expiration bug']));

        $this->assertQueuedOnce(RecordIncomingFactoryRequest::class);

        $this->workTheQueue();

        $request = FactoryRequest::sole();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNotNull($request->execution_received_at);
        $this->assertNotNull($request->workspace_prepared_at);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_a_redelivered_queued_submission_creates_no_second_request_or_qualification(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted(['request' => 'Fix the session expiration bug']));

        app()->call([$job, 'handle']);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertQueuedOnce(QualifyFactoryRequest::class);

        // The queue hands the very same message to another worker.
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertQueuedOnce(QualifyFactoryRequest::class);
    }

    public function test_a_duplicate_http_submission_schedules_no_second_qualification(): void
    {
        $envelope = [
            'request' => 'Fix the session expiration bug',
            'external_id' => 'submission-123',
        ];

        $this->submit($envelope)->assertCreated();
        $this->submit($envelope)->assertOk();

        $this->assertSame(1, FactoryRequest::count());
        $this->assertQueuedOnce(QualifyFactoryRequest::class);
    }

    public function test_a_conflicting_submission_schedules_nothing(): void
    {
        $this->submit(['request' => 'Fix the session expiration bug', 'external_id' => 'submission-123'])
            ->assertCreated();

        DB::table('jobs')->delete();

        $this->submit(['request' => 'Delete the production database', 'external_id' => 'submission-123'])
            ->assertStatus(409);

        $this->assertNothingQueued(QualifyFactoryRequest::class);
    }

    public function test_a_malformed_submission_schedules_nothing(): void
    {
        $this->submit(['context' => ['repository' => 'my-application']], target: false)->assertStatus(422);

        $this->assertSame(0, FactoryRequest::count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * A resubmission is not a restart. Whatever has become of a recorded
     * request, recognising it again returns it and schedules nothing: resuming
     * it is an operator's decision.
     */
    public function test_a_duplicate_submission_never_restarts_a_request_that_has_moved_on(): void
    {
        foreach (FactoryRequestStatus::cases() as $index => $status) {
            $envelope = ['request' => 'Fix the session expiration bug', 'external_id' => "submission-{$index}"];

            $this->submit($envelope)->assertCreated();

            FactoryRequest::where('external_id', $envelope['external_id'])->update(['status' => $status->value]);
            DB::table('jobs')->delete();

            $this->submit($envelope)->assertOk()->assertJsonPath('status', $status->value);

            $this->assertSame(0, DB::table('jobs')->count(), "A {$status->value} request was rescheduled.");
        }
    }

    /**
     * Requests recorded before this milestone have no qualification job and do
     * not acquire one by being read, resubmitted or waited on. That holds for
     * a request recorded before repository targeting too: it is preserved,
     * readable, and migrated into no new work.
     */
    public function test_a_request_recorded_before_this_milestone_is_not_re_ingested(): void
    {
        $legacy = FactoryRequest::factory()->untargeted()->create([
            'external_id' => 'submission-legacy',
            'status' => FactoryRequestStatus::Received,
        ]);

        $this->read($legacy->id)->assertOk()->assertJson(['status' => 'received']);

        $this->workTheQueue();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(FactoryRequestStatus::Received, $legacy->refresh()->status);
        $this->assertNull($legacy->repository_id);
        $this->assertNull($legacy->target_ref);
    }

    private function submit(array $envelope, bool $target = true)
    {
        return $this->postJson('/api/factory-requests', $target ? $this->targeted($envelope) : $envelope, [
            'Authorization' => 'Bearer test-token',
        ]);
    }

    private function read(string $id)
    {
        return $this->getJson("/api/factory-requests/{$id}", [
            'Authorization' => 'Bearer test-token',
        ]);
    }

    /** @return array<string, mixed> */
    private function acceptance(string $strategy = 'FixBug'): array
    {
        return [
            'accepted' => true,
            'strategy' => $strategy,
            'reason' => 'The request falls within exactly one supported strategy.',
        ];
    }
}
