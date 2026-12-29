<?php

namespace Tests\Feature\Intake;

use App\Enums\FactoryRequestStatus;
use App\Jobs\RecordIncomingFactoryRequest;
use App\Models\FactoryRequest;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

class QueueIntakeTest extends TestCase
{
    use RefreshDatabase, TargetsARepository;

    public function test_it_records_a_valid_request_as_received(): void
    {
        RecordIncomingFactoryRequest::dispatchSync($this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ]));

        $recorded = FactoryRequest::sole();

        $this->assertSame(FactoryRequestStatus::Received, $recorded->status);
        $this->assertSame('Fix the session expiration bug', $recorded->originalRequest());
        $this->assertSame(['repository' => 'my-application'], $recorded->originalContext());
    }

    public function test_it_fails_a_malformed_envelope_without_recording_it(): void
    {
        $job = new RecordIncomingFactoryRequest(['context' => ['repository' => 'x']]);

        $this->assertJobFailed($job);
        $this->assertSame(0, FactoryRequest::count());
    }

    public function test_a_repeated_delivery_does_not_create_a_duplicate(): void
    {
        $envelope = $this->targeted([
            'request' => 'Fix the session expiration bug',
            'external_id' => 'submission-123',
        ]);

        RecordIncomingFactoryRequest::dispatchSync($envelope);
        $first = FactoryRequest::sole();

        RecordIncomingFactoryRequest::dispatchSync($envelope);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame($first->id, FactoryRequest::sole()->id);
    }

    public function test_a_conflicting_delivery_fails_without_mutating_prior_data(): void
    {
        RecordIncomingFactoryRequest::dispatchSync($this->targeted([
            'request' => 'Fix the session expiration bug',
            'external_id' => 'submission-123',
        ]));

        $job = new RecordIncomingFactoryRequest($this->targeted([
            'request' => 'Delete the production database',
            'external_id' => 'submission-123',
        ]));

        $this->assertJobFailed($job);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame(
            'Fix the session expiration bug',
            FactoryRequest::sole()->originalRequest(),
        );
    }

    public function test_the_job_can_be_queued(): void
    {
        Queue::fake();

        RecordIncomingFactoryRequest::dispatch(['request' => 'Fix the session expiration bug']);

        Queue::assertPushed(RecordIncomingFactoryRequest::class, function ($job) {
            return $job->envelope['request'] === 'Fix the session expiration bug';
        });
    }

    public function test_the_job_is_dispatched_onto_the_configured_queue(): void
    {
        Queue::fake();

        config(['factory.intake.queue' => 'intake']);

        RecordIncomingFactoryRequest::dispatch(['request' => 'Fix the session expiration bug']);

        Queue::assertPushedOn('intake', RecordIncomingFactoryRequest::class);
    }

    public function test_the_configured_queue_can_still_be_overridden_at_dispatch(): void
    {
        Queue::fake();

        config(['factory.intake.queue' => 'intake']);

        RecordIncomingFactoryRequest::dispatch(['request' => 'Fix the session expiration bug'])
            ->onQueue('urgent');

        Queue::assertPushedOn('urgent', RecordIncomingFactoryRequest::class);
    }

    public function test_it_preserves_a_list_shaped_context(): void
    {
        // Context is validated as an array, so a JSON array is as acceptable
        // as a JSON object; both are structured data worth preserving.
        $context = [
            ['file' => 'app/Models/User.php', 'line' => 42],
            ['file' => 'app/Http/Kernel.php', 'line' => 7],
        ];

        RecordIncomingFactoryRequest::dispatchSync($this->targeted([
            'request' => 'Investigate the connection resets',
            'context' => $context,
        ]));

        $this->assertSame($context, FactoryRequest::sole()->originalContext());
    }

    public function test_it_rejects_a_scalar_context(): void
    {
        $job = new RecordIncomingFactoryRequest($this->targeted([
            'request' => 'Investigate the connection resets',
            'context' => 'just a string',
        ]));

        $this->assertJobFailed($job);
        $this->assertSame(0, FactoryRequest::count());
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
