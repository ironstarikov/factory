<?php

namespace Tests\Feature\Execution;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\FactoryRequest;
use App\Qualification\RequestQualificationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The execution entry point.
 *
 * It receives qualified work and records that it did. It executes nothing, and
 * these tests pin down both halves of that: the receipt it writes, and the work
 * it must not do.
 */
class ExecuteFactoryRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_receipt_of_a_qualified_request(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        $request->refresh();

        $this->assertNotNull($request->execution_received_at);

        // Receipt is not progress: the request is still qualified, because the
        // requested work has not been performed.
        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
    }

    #[DataProvider('ineligibleRequests')]
    public function test_it_refuses_a_request_that_is_not_accepted_qualified_work(array $attributes): void
    {
        $request = $this->qualifiedRequest();
        $request->forceFill($attributes)->saveQuietly();

        $this->runJob($request);

        $this->assertNull($request->refresh()->execution_received_at);
    }

    public static function ineligibleRequests(): array
    {
        $acceptance = [
            'accepted' => true,
            'strategy' => QualificationStrategy::FixBug->value,
            'reason' => 'The request falls within exactly one supported strategy.',
        ];

        return [
            'received' => [['status' => FactoryRequestStatus::Received->value]],
            'qualifying' => [['status' => FactoryRequestStatus::Qualifying->value]],
            'denied' => [[
                'status' => FactoryRequestStatus::Denied->value,
                'strategy' => null,
                'qualification_result' => json_encode(['accepted' => false, 'strategy' => null, 'reason' => 'No.']),
            ]],
            'failed' => [[
                'status' => FactoryRequestStatus::Failed->value,
                'strategy' => null,
                'qualification_result' => json_encode(['accepted' => null, 'strategy' => null, 'failure' => []]),
            ]],
            'unsupported strategy' => [['strategy' => 'RewriteEverything']],
            'missing strategy' => [['strategy' => null]],
            'decision is not an acceptance' => [[
                'qualification_result' => json_encode(['accepted' => false] + $acceptance),
            ]],
            'no decision at all' => [['qualification_result' => null]],
        ];
    }

    public function test_an_unknown_request_is_acknowledged_without_doing_anything(): void
    {
        $this->runJob(null, '01ARZ3NDEKTSV4RRFFQ69G5FAV');

        $this->assertSame(0, FactoryRequest::count());
    }

    public function test_a_repeated_delivery_preserves_the_original_receipt(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        $first = $request->refresh()->execution_received_at;

        $this->travel(5)->minutes();

        $this->runJob($request);
        $this->runJob($request);

        $this->assertTrue($first->equalTo($request->refresh()->execution_received_at));
        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
    }

    public function test_it_trusts_the_persisted_request_rather_than_its_own_payload(): void
    {
        $request = $this->qualifiedRequest(QualificationStrategy::RunTests);

        $job = new ExecuteFactoryRequest($request->id);

        // Everything the entry point acts on comes from the row. The message
        // carries one identifier, so there is no strategy, instruction or
        // context in it that a forged delivery could substitute.
        $this->assertFalse(property_exists($job, 'strategy'));
        $this->assertFalse(property_exists($job, 'context'));
        $this->assertStringNotContainsString(QualificationStrategy::RunTests->value, serialize($job));

        app()->call([$job, 'handle']);

        $this->assertSame(QualificationStrategy::RunTests->value, $request->refresh()->strategy);
        $this->assertNotNull($request->execution_received_at);
    }

    public function test_it_executes_nothing_and_changes_nothing_else(): void
    {
        Queue::fake();
        RequestQualificationAgent::fake([]);

        $request = $this->qualifiedRequest();

        $before = $request->fresh()->getAttributes();

        app()->call([new ExecuteFactoryRequest($request->id), 'handle']);

        $request->refresh();

        // No AI, no further work, no second request.
        RequestQualificationAgent::assertNeverPrompted();
        Queue::assertNothingPushed();
        $this->assertSame(1, FactoryRequest::count());

        // The original submission and the qualification decision are untouched;
        // the receipt timestamp is the only thing that moved.
        $this->assertSame($before['payload'], $request->getAttributes()['payload']);
        $this->assertSame($before['payload_hash'], $request->payload_hash);
        $this->assertSame($before['status'], $request->getAttributes()['status']);
        $this->assertSame($before['strategy'], $request->strategy);
        $this->assertSame($before['qualification_result'], $request->getAttributes()['qualification_result']);
        $this->assertNull($before['execution_received_at']);
    }

    public function test_it_is_dispatched_onto_the_configured_queue(): void
    {
        Queue::fake();

        config(['factory.execution.queue' => 'execution']);

        ExecuteFactoryRequest::dispatch('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        Queue::assertPushedOn('execution', ExecuteFactoryRequest::class);
    }

    public function test_it_is_independently_dispatchable_and_runs_on_a_worker(): void
    {
        $request = $this->qualifiedRequest();

        ExecuteFactoryRequest::dispatch($request->id);

        $this->assertSame(1, DB::table('jobs')->count());

        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1]);

        $this->assertNotNull($request->refresh()->execution_received_at);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    private function qualifiedRequest(
        QualificationStrategy $strategy = QualificationStrategy::FixBug,
    ): FactoryRequest {
        return FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => $strategy->value,
            'qualification_result' => [
                'accepted' => true,
                'strategy' => $strategy->value,
                'reason' => 'The request falls within exactly one supported strategy.',
            ],
        ]);
    }

    private function runJob(?FactoryRequest $request, ?string $id = null): void
    {
        app()->call([new ExecuteFactoryRequest($id ?? $request->id), 'handle']);
    }
}
