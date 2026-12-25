<?php

namespace Tests\Unit\Intake;

use App\Enums\FactoryRequestStatus;
use App\Intake\ImmutablePayloadException;
use App\Models\FactoryRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FactoryRequestImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_original_payload_cannot_be_changed(): void
    {
        $request = FactoryRequest::factory()->create();

        $request->payload = ['request' => 'Something else'];

        $this->expectException(ImmutablePayloadException::class);

        $request->save();
    }

    public function test_the_external_id_cannot_be_changed(): void
    {
        $request = FactoryRequest::factory()->create(['external_id' => 'submission-123']);

        $request->external_id = 'submission-456';

        $this->expectException(ImmutablePayloadException::class);

        $request->save();
    }

    public function test_the_submission_id_cannot_be_changed(): void
    {
        $request = FactoryRequest::factory()->create(['submission_id' => 'submission-abc']);

        $request->submission_id = 'submission-def';

        $this->expectException(ImmutablePayloadException::class);

        $request->save();
    }

    public function test_qualification_metadata_can_be_written(): void
    {
        $request = FactoryRequest::factory()->create();

        $request->update([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => 'FixBug',
            'qualification_result' => ['objective' => 'Fix the session expiration bug'],
        ]);

        $this->assertSame(FactoryRequestStatus::Qualified, $request->fresh()->status);
        $this->assertSame('FixBug', $request->fresh()->strategy);
    }
}
