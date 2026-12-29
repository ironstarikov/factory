<?php

namespace Tests\Feature\Pipeline;

use App\Enums\FactoryRequestStatus;
use App\Intake\IntakePayload;
use App\Intake\RequestIntake;
use App\Jobs\ExecuteFactoryRequest;
use App\Jobs\QualifyFactoryRequest;
use App\Models\FactoryRequest;
use App\Qualification\InvalidQualificationResponseException;
use App\Qualification\RequestQualificationAgent;
use App\Queue\InternalQueue;
use App\Queue\UnsupportedInternalQueueException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\InspectsTheDatabaseQueue;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

/**
 * The two handovers, verified against the actual database queue.
 *
 * Nothing here is faked away: these tests read and roll back real `jobs` rows
 * inside real transactions, because a transactional guarantee asserted through
 * Queue::fake() or the sync driver would be asserting nothing.
 */
class TransactionalHandoverTest extends TestCase
{
    use InspectsTheDatabaseQueue, RefreshDatabase, TargetsARepository;

    public function test_committing_intake_keeps_both_the_request_and_its_qualification_job(): void
    {
        $this->intake()->record($this->payload());

        $this->assertSame(1, FactoryRequest::count());

        $queued = $this->assertQueuedOnce(QualifyFactoryRequest::class);
        $this->assertSame(FactoryRequest::sole()->id, $this->restoreQueuedJob($queued)->factoryRequestId);
    }

    public function test_rolling_back_intake_removes_both_the_request_and_its_qualification_job(): void
    {
        try {
            DB::transaction(function (): void {
                $this->intake()->record($this->payload());

                $this->assertSame(1, FactoryRequest::count());
                $this->assertQueuedOnce(QualifyFactoryRequest::class);

                throw new RuntimeException('The caller abandoned the work.');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(0, FactoryRequest::count());
        $this->assertNothingQueued(QualifyFactoryRequest::class);
    }

    public function test_a_failure_inserting_the_qualification_job_leaves_no_accepted_request_behind(): void
    {
        // The queue table is gone, so publishing the handover cannot succeed.
        Schema::drop('jobs');

        try {
            $this->intake()->record($this->payload());
            $this->fail('The failed queue insert should have surfaced.');
        } catch (QueryException) {
            // Expected: the queue retries the delivery, or the HTTP caller is
            // told the submission failed. Either way nothing was accepted.
        }

        $this->assertSame(0, FactoryRequest::count());
    }

    public function test_committing_qualification_keeps_both_the_decision_and_the_execution_job(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = $this->recordedRequest();

        app()->call([new QualifyFactoryRequest($request->id), 'handle']);

        $this->assertSame(FactoryRequestStatus::Qualified, $request->refresh()->status);

        $queued = $this->assertQueuedOnce(ExecuteFactoryRequest::class);
        $this->assertSame($request->id, $this->restoreQueuedJob($queued)->factoryRequestId);
    }

    public function test_rolling_back_qualification_removes_both_the_decision_and_the_execution_job(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = $this->recordedRequest();

        try {
            DB::transaction(function () use ($request): void {
                app()->call([new QualifyFactoryRequest($request->id), 'handle']);

                $this->assertSame(FactoryRequestStatus::Qualified, $request->fresh()->status);
                $this->assertQueuedOnce(ExecuteFactoryRequest::class);

                throw new RuntimeException('The worker was interrupted.');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(FactoryRequestStatus::Received, $request->fresh()->status);
        $this->assertNull($request->fresh()->strategy);
        $this->assertNothingQueued(ExecuteFactoryRequest::class);
    }

    public function test_a_failure_inserting_the_execution_job_leaves_no_falsely_qualified_request(): void
    {
        RequestQualificationAgent::fake([$this->acceptance()]);

        $request = $this->recordedRequest();

        Schema::drop('jobs');

        $job = new QualifyFactoryRequest($request->id);

        try {
            app()->call([$job, 'handle']);
            $this->fail('The failed queue insert should have surfaced to the queue.');
        } catch (QueryException) {
            // Expected: a technical failure, retried by the queue under the
            // claim this attempt still holds.
        }

        $request->refresh();

        // Claimed, not qualified: the decision rolled back with the handover.
        $this->assertSame(FactoryRequestStatus::Qualifying, $request->status);
        $this->assertSame($job->claimId, $request->qualification_claim_id);
        $this->assertNull($request->strategy);
        $this->assertNull($request->qualification_result);
        $this->assertNull($request->execution_received_at);
    }

    public function test_a_denied_decision_commits_without_any_execution_job(): void
    {
        RequestQualificationAgent::fake([[
            'accepted' => false,
            'strategy' => null,
            'reason' => 'The request describes no supported objective.',
        ]]);

        $request = $this->recordedRequest();

        app()->call([new QualifyFactoryRequest($request->id), 'handle']);

        $this->assertSame(FactoryRequestStatus::Denied, $request->refresh()->status);
        $this->assertNothingQueued(ExecuteFactoryRequest::class);
    }

    public function test_a_qualification_redelivery_after_a_successful_handover_queues_no_second_execution(): void
    {
        RequestQualificationAgent::fake([$this->acceptance(), $this->acceptance()]);

        $request = $this->recordedRequest();

        app()->call([new QualifyFactoryRequest($request->id), 'handle']);
        app()->call([new QualifyFactoryRequest($request->id), 'handle']);

        // A redelivery of the very same job, claim ID included.
        $redelivered = new QualifyFactoryRequest($request->id, 'original-claim');
        app()->call([$redelivered, 'handle']);

        RequestQualificationAgent::assertPromptedTimes(1);
        $this->assertQueuedOnce(ExecuteFactoryRequest::class);
    }

    public function test_an_attempt_that_lost_its_claim_queues_no_execution(): void
    {
        $request = $this->recordedRequest();

        $job = new QualifyFactoryRequest($request->id);

        // The provider answers, but by then another attempt holds the request.
        RequestQualificationAgent::fake(function () use ($request) {
            $request->forceFill(['qualification_claim_id' => 'someone-else'])->saveQuietly();

            return $this->acceptance();
        });

        app()->call([$job, 'handle']);

        $this->assertSame(FactoryRequestStatus::Qualifying, $request->refresh()->status);
        $this->assertNull($request->qualification_result);
        $this->assertNothingQueued(ExecuteFactoryRequest::class);
    }

    public function test_an_invalid_ai_response_queues_no_execution(): void
    {
        RequestQualificationAgent::fake([['accepted' => true, 'strategy' => 'RewriteEverything', 'reason' => 'Fine.']]);

        $request = $this->recordedRequest();

        try {
            app()->call([new QualifyFactoryRequest($request->id), 'handle']);
            $this->fail('An unusable response should have surfaced to the queue.');
        } catch (InvalidQualificationResponseException) {
            // Expected.
        }

        $this->assertSame(FactoryRequestStatus::Qualifying, $request->refresh()->status);
        $this->assertNothingQueued(ExecuteFactoryRequest::class);
    }

    public function test_a_failed_request_queues_no_execution(): void
    {
        $request = $this->recordedRequest();

        $job = new QualifyFactoryRequest($request->id);
        $request->claimForQualification($job->claimId, 900);

        $job->failed(new RuntimeException('The provider never answered.'));

        $this->assertSame(FactoryRequestStatus::Failed, $request->refresh()->status);
        $this->assertNothingQueued(ExecuteFactoryRequest::class);
    }

    /**
     * The handover depends on the queue being an ordinary table on the same
     * connection. A configuration that cannot provide that fails before
     * anything is written, rather than degrading to a non-atomic handover.
     */
    #[DataProvider('unusableQueueConfigurations')]
    public function test_an_incompatible_queue_configuration_fails_without_recording_anything(
        array $configuration,
        string $expected,
    ): void {
        config($configuration);

        try {
            $this->intake()->record($this->payload());
            $this->fail('An incompatible queue configuration should have been refused.');
        } catch (UnsupportedInternalQueueException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
        }

        $this->assertSame(0, FactoryRequest::count());
    }

    public static function unusableQueueConfigurations(): array
    {
        return [
            'sync' => [['queue.default' => 'sync'], 'require the [database] queue driver'],
            'redis' => [['queue.default' => 'redis'], 'require the [database] queue driver'],
            'sqs' => [['queue.default' => 'sqs'], 'require the [database] queue driver'],
            'unknown connection' => [['queue.default' => 'nowhere'], 'uses [none]'],
            'after commit' => [
                ['queue.connections.database.after_commit' => true],
                'dispatch after commit',
            ],
            'another database' => [
                ['queue.connections.database.connection' => 'mysql'],
                'cannot share one transaction',
            ],
        ];
    }

    public function test_the_default_configuration_is_a_transactional_queue(): void
    {
        $this->assertSame(
            config('database.default'),
            InternalQueue::assertTransactional(null),
        );
    }

    private function intake(): RequestIntake
    {
        return app(RequestIntake::class);
    }

    private function payload(): IntakePayload
    {
        return IntakePayload::fromArray($this->targeted(['request' => 'Fix the session expiration bug']));
    }

    private function recordedRequest(): FactoryRequest
    {
        return FactoryRequest::factory()->create(['status' => FactoryRequestStatus::Received]);
    }

    /** @return array<string, mixed> */
    private function acceptance(): array
    {
        return [
            'accepted' => true,
            'strategy' => 'FixBug',
            'reason' => 'The request falls within exactly one supported strategy.',
        ];
    }
}
