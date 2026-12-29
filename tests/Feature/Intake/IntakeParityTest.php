<?php

namespace Tests\Feature\Intake;

use App\Jobs\RecordIncomingFactoryRequest;
use App\Models\FactoryRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

/**
 * Both entry points must persist equivalent envelopes through the same logic.
 */
class IntakeParityTest extends TestCase
{
    use RefreshDatabase, TargetsARepository;

    public function test_both_entry_points_persist_equivalent_requests_identically(): void
    {
        config()->set('factory.intake.token', 'test-token');

        $envelope = $this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application', 'unknown' => ['field' => true]],
        ]);

        $this->postJson('/api/factory-requests', $envelope, [
            'Authorization' => 'Bearer test-token',
        ])->assertCreated();

        RecordIncomingFactoryRequest::dispatchSync($envelope);

        [$viaHttp, $viaQueue] = FactoryRequest::orderBy('id')->get()->all();

        $this->assertNotSame($viaHttp->id, $viaQueue->id);
        $this->assertSame($viaHttp->payload, $viaQueue->payload);
        $this->assertSame($viaHttp->payload_hash, $viaQueue->payload_hash);
        $this->assertSame($viaHttp->status, $viaQueue->status);
        $this->assertSame($viaHttp->external_id, $viaQueue->external_id);
        $this->assertSame($viaHttp->repository_id, $viaQueue->repository_id);
        $this->assertSame($viaHttp->target_ref, $viaQueue->target_ref);
    }

    public function test_the_http_entry_point_stores_the_request_verbatim(): void
    {
        config()->set('factory.intake.token', 'test-token');

        // Surrounding whitespace is part of the original submission; the
        // framework's global sanitisers must not rewrite it, or the two entry
        // points would persist different originals.
        $envelope = $this->targeted(['request' => "  Fix the session expiration bug\n"]);

        $this->postJson('/api/factory-requests', $envelope, [
            'Authorization' => 'Bearer test-token',
        ])->assertCreated();

        RecordIncomingFactoryRequest::dispatchSync($envelope);

        [$viaHttp, $viaQueue] = FactoryRequest::orderBy('id')->get()->all();

        $this->assertSame("  Fix the session expiration bug\n", $viaHttp->originalRequest());
        $this->assertSame($viaHttp->payload, $viaQueue->payload);
    }

    public function test_an_identified_submission_is_shared_across_entry_points(): void
    {
        config()->set('factory.intake.token', 'test-token');

        $envelope = $this->targeted([
            'request' => 'Fix the session expiration bug',
            'external_id' => 'submission-123',
        ]);

        RecordIncomingFactoryRequest::dispatchSync($envelope);

        $this->postJson('/api/factory-requests', $envelope, [
            'Authorization' => 'Bearer test-token',
        ])->assertOk();

        $this->assertSame(1, FactoryRequest::count());
    }
}
