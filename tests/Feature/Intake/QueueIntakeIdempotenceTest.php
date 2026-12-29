<?php

namespace Tests\Feature\Intake;

use App\Intake\IntakePayload;
use App\Jobs\RecordIncomingFactoryRequest;
use App\Models\FactoryRequest;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

/**
 * Idempotence of queued intake.
 *
 * The queue acknowledges a message only after the request is durably recorded,
 * so a worker killed between the commit and the acknowledgement causes the same
 * message to be delivered again. These tests pin down that a redelivery records
 * nothing new, while two submissions that merely look alike stay independent.
 */
class QueueIntakeIdempotenceTest extends TestCase
{
    use RefreshDatabase, TargetsARepository;

    public function test_a_redelivered_submission_without_an_external_id_records_one_request(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ]));

        // The worker recorded the request, then died before acknowledging it.
        $this->runJob($job);
        $first = FactoryRequest::sole();

        // The queue hands the very same message to another worker.
        $this->runJob($job);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame($first->id, FactoryRequest::sole()->id);
        $this->assertSame($job->submissionId, $first->submission_id);
        $this->assertNull($first->external_id);
    }

    public function test_a_redelivery_after_a_successful_write_changes_nothing_about_the_record(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ]));

        $this->runJob($job);

        $before = FactoryRequest::sole()->only(['id', 'payload', 'payload_hash', 'submission_id', 'created_at']);

        $this->runJob($job);
        $this->runJob($job);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertEquals($before, FactoryRequest::sole()->only(array_keys($before)));
    }

    public function test_submission_identity_survives_serialisation(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted(['request' => 'Fix the session expiration bug']));

        /** @var RecordIncomingFactoryRequest $restored */
        $restored = unserialize(serialize($job));

        $this->assertSame($job->submissionId, $restored->submissionId);
        $this->assertSame($job->envelope, $restored->envelope);

        // A worker that picks the message up fresh must still recognise the
        // request its predecessor already wrote.
        $this->runJob($job);
        $this->runJob($restored);

        $this->assertSame(1, FactoryRequest::count());
    }

    public function test_two_independently_created_jobs_with_identical_content_stay_independent(): void
    {
        $envelope = $this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ]);

        $this->runJob(new RecordIncomingFactoryRequest($envelope));
        $this->runJob(new RecordIncomingFactoryRequest($envelope));

        // Identical content is not identity: these are two genuine submissions.
        $this->assertSame(2, FactoryRequest::count());
        $this->assertCount(2, FactoryRequest::pluck('submission_id')->unique());
        $this->assertCount(1, FactoryRequest::pluck('payload_hash')->unique());
    }

    public function test_concurrent_deliveries_of_the_same_submission_resolve_to_one_request(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted(['request' => 'Fix the session expiration bug']));

        $payload = IntakePayload::fromArray($job->envelope);

        // A competing worker commits the same submission in the window between
        // this one's lookup and its own insert, so the unique index — not a
        // read-then-write in PHP — is what resolves the race.
        //
        // The competitor is committed outside this delivery's own transaction,
        // which is what makes it a competitor: intake now records the request
        // and its qualification job as one transaction, so anything written
        // inside that transaction would simply roll back with it.
        $competed = false;

        DB::listen(function ($query) use (&$competed, $job, $payload): void {
            if ($competed || ! str_contains($query->sql, '"submission_id" = ?')) {
                return;
            }

            $competed = true;

            DB::table('factory_requests')->insert([
                'id' => (string) Str::ulid(),
                'external_id' => null,
                'submission_id' => $job->submissionId,
                'repository_id' => $payload->repositoryId,
                'target_ref' => 'main',
                'payload' => json_encode($payload->originalPayload()),
                'payload_hash' => $payload->hash(),
                'status' => 'received',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->runJob($job);

        $this->assertTrue($competed, 'The competing insert was never made.');
        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame($job->submissionId, FactoryRequest::sole()->submission_id);

        // The losing insert took its own qualification job down with it, and
        // the winner — a bare row, written by no entry point — scheduled none.
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_reusing_a_submission_id_with_different_content_does_not_overwrite(): void
    {
        $submissionId = (string) Str::ulid();

        $this->runJob(new RecordIncomingFactoryRequest(
            $this->targeted(['request' => 'Fix the session expiration bug']),
            $submissionId,
        ));

        $conflicting = new RecordIncomingFactoryRequest(
            $this->targeted(['request' => 'Delete the production database']),
            $submissionId,
        );

        $this->assertJobFailed($conflicting);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame('Fix the session expiration bug', FactoryRequest::sole()->originalRequest());
    }

    public function test_an_external_id_still_governs_deduplication_between_two_queued_jobs(): void
    {
        $envelope = $this->targeted([
            'request' => 'Fix the session expiration bug',
            'external_id' => 'submission-123',
        ]);

        // Two separate jobs, so two different submission IDs, but one caller
        // identity: the caller's external ID is what decides.
        $this->runJob(new RecordIncomingFactoryRequest($envelope));
        $this->runJob(new RecordIncomingFactoryRequest($envelope));

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame('submission-123', FactoryRequest::sole()->external_id);
    }

    public function test_the_submission_id_stays_out_of_the_original_payload(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ]));

        $this->runJob($job);

        $recorded = FactoryRequest::sole();

        $this->assertSame(['repository_id', 'request', 'context'], array_keys($recorded->payload));
        $this->assertStringNotContainsString($job->submissionId, json_encode($recorded->payload));
    }

    public function test_an_http_submission_carries_no_submission_id(): void
    {
        config()->set('factory.intake.token', 'test-token');

        $this->postJson('/api/factory-requests', $this->targeted([
            'request' => 'Fix the session expiration bug',
        ]), ['Authorization' => 'Bearer test-token'])->assertCreated();

        $this->assertNull(FactoryRequest::sole()->submission_id);
    }

    private function runJob(RecordIncomingFactoryRequest $job): void
    {
        app()->call([$job, 'handle']);
    }

    /**
     * Runs the job the way a worker would, asserting it marked itself failed
     * rather than throwing (which the worker would treat as retryable).
     */
    private function assertJobFailed(RecordIncomingFactoryRequest $job): void
    {
        $queueJob = \Mockery::mock(Job::class);
        $queueJob->shouldReceive('fail')->once();
        $queueJob->shouldReceive('hasFailed')->andReturn(false);
        $queueJob->shouldReceive('uuid')->andReturn('test-uuid');

        $job->setJob($queueJob);

        app()->call([$job, 'handle']);
    }
}
