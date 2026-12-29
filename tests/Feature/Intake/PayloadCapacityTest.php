<?php

namespace Tests\Feature\Intake;

use App\Jobs\RecordIncomingFactoryRequest;
use App\Models\FactoryRequest;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

/**
 * How much a request may carry, and what happens when it carries too much.
 *
 * Context is where a submission brings its specifications, logs, schemas and
 * code excerpts, so the limit is generous and applies to the envelope as a
 * whole. What is accepted is stored exactly as submitted; what is too large is
 * refused outright rather than trimmed to fit.
 */
class PayloadCapacityTest extends TestCase
{
    use RefreshDatabase, TargetsARepository;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('factory.intake.token', 'test-token');
    }

    public function test_the_default_limit_is_one_mebibyte(): void
    {
        $this->assertSame(1048576, (int) config('factory.intake.max_payload_bytes'));
    }

    public function test_it_accepts_a_large_context_and_stores_it_unchanged(): void
    {
        // Close to the limit, but within it.
        $log = str_repeat('E: connection reset by peer at 02:14:11 UTC. ', 20000);

        $context = [
            'error_log' => $log,
            'schema' => ['tables' => ['users' => ['columns' => ['id', 'email']]]],
            'excerpt' => "<?php\n\nclass Session {}\n",
        ];

        $response = $this->submit(['request' => 'Investigate the connection resets', 'context' => $context]);

        $response->assertCreated();

        $recorded = FactoryRequest::sole();

        $this->assertGreaterThan(800000, strlen($log));
        $this->assertSame($context, $recorded->originalContext());
        $this->assertSame($log, $recorded->originalContext()['error_log']);
    }

    public function test_it_rejects_an_oversized_envelope_with_an_explanation(): void
    {
        $response = $this->submit([
            'request' => 'Investigate the connection resets',
            'context' => ['error_log' => str_repeat('x', 1048577)],
        ]);

        $response->assertStatus(422);

        $this->assertSame(0, FactoryRequest::count());
        $this->assertStringContainsString(
            'exceeds the maximum of 1,048,576 bytes',
            $response->json('errors.envelope.0'),
        );
        $this->assertStringContainsString(
            'FACTORY_INTAKE_MAX_PAYLOAD_BYTES',
            $response->json('errors.envelope.0'),
        );
    }

    public function test_the_limit_is_configurable(): void
    {
        // The limit is measured on the whole envelope, targeting included.
        config()->set('factory.intake.max_payload_bytes', 256);

        $this->submit(['request' => 'Fix the session expiration bug'])->assertCreated();

        $this->submit([
            'request' => 'Fix the session expiration bug',
            'context' => ['notes' => str_repeat('x', 256)],
        ])->assertStatus(422);

        config()->set('factory.intake.max_payload_bytes', 4096);

        $this->submit([
            'request' => 'Fix the session expiration bug',
            'context' => ['notes' => str_repeat('x', 256)],
        ])->assertCreated();
    }

    public function test_both_entry_points_apply_the_same_limit(): void
    {
        config()->set('factory.intake.max_payload_bytes', 512);

        $oversized = [
            'request' => 'Investigate the connection resets',
            'context' => ['error_log' => str_repeat('x', 1024)],
        ];

        $this->submit($oversized)->assertStatus(422);
        $this->assertJobFailed(new RecordIncomingFactoryRequest($this->targeted($oversized)));

        $this->assertSame(0, FactoryRequest::count());

        $acceptable = ['request' => 'Investigate the connection resets'];

        $this->submit($acceptable)->assertCreated();
        RecordIncomingFactoryRequest::dispatchSync($this->targeted($acceptable));

        $this->assertSame(2, FactoryRequest::count());
    }

    public function test_the_limit_is_measured_in_bytes_not_characters(): void
    {
        config()->set('factory.intake.max_payload_bytes', 256);

        // 120 three-byte characters are 360 bytes of UTF-8, well over the
        // limit, even though they are only 120 characters.
        $multibyte = str_repeat('設', 120);

        $this->assertSame(120, mb_strlen($multibyte));
        $this->assertSame(360, strlen($multibyte));

        $this->submit([
            'request' => 'Review the specification',
            'context' => ['specification' => $multibyte],
        ])->assertStatus(422);

        $this->assertSame(0, FactoryRequest::count());
    }

    public function test_accepted_multibyte_context_is_stored_verbatim(): void
    {
        $context = ['specification' => '設計仕様 — "quoted", /slashed/, emoji 🚀'];

        $this->submit(['request' => 'Review the specification', 'context' => $context])->assertCreated();

        $this->assertSame($context, FactoryRequest::sole()->originalContext());
    }

    public function test_it_preserves_deeply_nested_and_unknown_context_fields(): void
    {
        $context = [
            'architecture' => [
                'services' => [
                    ['name' => 'intake', 'depends_on' => ['database' => ['driver' => 'sqlite']]],
                ],
            ],
            'a_field_the_factory_has_never_heard_of' => ['kept' => [1, 2, ['deep' => true]]],
            'empty_list' => [],
        ];

        $this->submit(['request' => 'Design a caching component', 'context' => $context])->assertCreated();

        $recorded = FactoryRequest::sole();

        $this->assertSame($context, $recorded->originalContext());
        $this->assertSame(['repository_id', 'request', 'context'], array_keys($recorded->payload));
    }

    public function test_the_natural_language_request_keeps_its_own_length_limit(): void
    {
        // Well inside the payload limit, but past the request limit.
        $this->submit(['request' => str_repeat('x', 20001)])->assertStatus(422);

        $this->submit(['request' => str_repeat('x', 20000)])->assertCreated();
    }

    public function test_data_that_cannot_be_encoded_as_json_is_rejected_rather_than_hashed(): void
    {
        // Only the queue entry point can carry native PHP values; invalid
        // UTF-8 is what a JSON body would have already refused.
        $job = new RecordIncomingFactoryRequest($this->targeted([
            'request' => 'Investigate the connection resets',
            'context' => ['error_log' => "\xB1\x31invalid utf-8"],
        ]));

        $this->assertJobFailed($job);
        $this->assertSame(0, FactoryRequest::count());
    }

    /** @param array<string, mixed> $envelope */
    private function submit(array $envelope): TestResponse
    {
        return $this->postJson('/api/factory-requests', $this->targeted($envelope), [
            'Authorization' => 'Bearer test-token',
        ]);
    }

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
