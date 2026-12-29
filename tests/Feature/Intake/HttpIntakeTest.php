<?php

namespace Tests\Feature\Intake;

use App\Enums\FactoryRequestStatus;
use App\Models\FactoryRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

class HttpIntakeTest extends TestCase
{
    use RefreshDatabase, TargetsARepository;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('factory.intake.token', 'test-token');
    }

    /**
     * Submit an envelope, targeted at a registered repository unless the test
     * states its own targeting — which the envelope-shape tests do, because
     * what they are testing is the targeting itself.
     */
    private function submit(array $envelope, ?string $token = 'test-token', bool $target = true)
    {
        return $this->postJson('/api/factory-requests', $target ? $this->targeted($envelope) : $envelope, array_filter([
            'Authorization' => $token === null ? null : 'Bearer '.$token,
        ]));
    }

    public function test_it_records_a_valid_request_as_received(): void
    {
        $response = $this->submit([
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', FactoryRequestStatus::Received->value)
            ->assertJsonPath('external_id', null);

        $recorded = FactoryRequest::sole();

        $this->assertSame(FactoryRequestStatus::Received, $recorded->status);
        $this->assertSame('Fix the session expiration bug', $recorded->originalRequest());
        $this->assertSame(['repository' => 'my-application'], $recorded->originalContext());
        $this->assertNull($recorded->strategy);
        $this->assertNull($recorded->qualification_result);
        $this->assertSame($recorded->id, $response->json('id'));
    }

    public function test_it_records_a_request_without_context(): void
    {
        $this->submit(['request' => 'Review the open pull request'])->assertCreated();

        $this->assertSame([], FactoryRequest::sole()->originalContext());
    }

    public function test_it_preserves_unknown_context_fields(): void
    {
        $context = [
            'repository' => 'my-application',
            'deadline' => '2027-01-01',
            'nested' => ['anything' => ['at' => 'all']],
        ];

        $this->submit(['request' => 'Do the thing', 'context' => $context])->assertCreated();

        $this->assertSame($context, FactoryRequest::sole()->originalContext());
    }

    /**
     * Context is validated as an array, which accepts a JSON object and
     * equally a JSON array. Both are structured data a caller may reasonably
     * send, and both are stored exactly as submitted.
     */
    public function test_it_accepts_and_preserves_a_list_shaped_context(): void
    {
        $context = [
            ['file' => 'app/Models/User.php', 'line' => 42],
            ['file' => 'app/Http/Kernel.php', 'line' => 7],
        ];

        $this->submit(['request' => 'Investigate the connection resets', 'context' => $context])
            ->assertCreated();

        $this->assertSame($context, FactoryRequest::sole()->originalContext());
    }

    public function test_it_records_requests_the_factory_may_later_find_unsupported(): void
    {
        // Intake does not interpret: nonsense is recorded verbatim and denied
        // later, during semantic qualification.
        $this->submit(['request' => 'Bake me a cake'])->assertCreated();

        $recorded = FactoryRequest::sole();

        $this->assertSame('Bake me a cake', $recorded->originalRequest());
        $this->assertSame(FactoryRequestStatus::Received, $recorded->status);
    }

    #[DataProvider('malformedEnvelopes')]
    public function test_it_rejects_malformed_envelopes_without_recording_them(array $envelope): void
    {
        $this->submit($envelope, target: false)->assertStatus(422)->assertJsonStructure(['message', 'errors']);

        $this->assertSame(0, FactoryRequest::count());
    }

    /**
     * Envelope shapes the transport refuses outright. Each states its own
     * targeting, so a valid repository ID is present wherever the point of the
     * case is some other field.
     */
    public static function malformedEnvelopes(): array
    {
        $repository = '01MAZS6N2DV7AYRV7DTE7RMKFW';

        return [
            'empty envelope' => [[]],
            'missing request' => [['repository_id' => $repository, 'context' => ['note' => 'x']]],
            'blank request' => [['repository_id' => $repository, 'request' => '   ']],
            'empty request' => [['repository_id' => $repository, 'request' => '']],
            'non-string request' => [['repository_id' => $repository, 'request' => ['nested']]],
            'scalar context' => [['repository_id' => $repository, 'request' => 'Do it', 'context' => 'repository']],
            'numeric context' => [['repository_id' => $repository, 'request' => 'Do it', 'context' => 42]],
            'blank external id' => [['repository_id' => $repository, 'request' => 'Do it', 'external_id' => ' ']],
            'non-string external id' => [['repository_id' => $repository, 'request' => 'Do it', 'external_id' => ['a']]],
            'unknown top level field' => [['repository_id' => $repository, 'request' => 'Do it', 'operation' => 'FixBug']],
            'oversized request' => [['repository_id' => $repository, 'request' => str_repeat('a', 20001)]],
            'missing repository id' => [['request' => 'Do it']],
            'null repository id' => [['repository_id' => null, 'request' => 'Do it']],
            'non-ulid repository id' => [['repository_id' => 'my-application', 'request' => 'Do it']],
            'non-string repository id' => [['repository_id' => 42, 'request' => 'Do it']],
            'empty ref' => [['repository_id' => $repository, 'request' => 'Do it', 'ref' => '']],
            'revision expression ref' => [['repository_id' => $repository, 'request' => 'Do it', 'ref' => 'main~2']],
            'repository url as a field' => [[
                'repository_id' => $repository,
                'request' => 'Do it',
                'clone_url' => 'https://github.com/owner/repository.git',
            ]],
            'credential as a field' => [[
                'repository_id' => $repository,
                'request' => 'Do it',
                'access_token' => 'github_pat_000',
            ]],
        ];
    }

    public function test_it_requires_a_bearer_token(): void
    {
        $this->submit(['request' => 'Do it'], token: null)->assertUnauthorized();
        $this->submit(['request' => 'Do it'], token: 'wrong')->assertUnauthorized();

        $this->assertSame(0, FactoryRequest::count());
    }

    public function test_it_refuses_intake_when_no_token_is_configured(): void
    {
        config()->set('factory.intake.token', null);

        $this->submit(['request' => 'Do it'], token: null)->assertStatus(503);
        $this->submit(['request' => 'Do it'], token: 'anything')->assertStatus(503);

        $this->assertSame(0, FactoryRequest::count());
    }

    public function test_a_repeated_identified_submission_reuses_the_existing_record(): void
    {
        $envelope = [
            'request' => 'Fix the session expiration bug',
            'context' => ['repository' => 'my-application'],
            'external_id' => 'submission-123',
        ];

        $first = $this->submit($envelope)->assertCreated();
        $second = $this->submit($envelope)->assertOk();

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, FactoryRequest::count());
    }

    public function test_context_key_order_does_not_make_a_repeat_look_like_a_conflict(): void
    {
        $this->submit([
            'request' => 'Do it',
            'context' => ['a' => 1, 'b' => 2],
            'external_id' => 'submission-123',
        ])->assertCreated();

        $this->submit([
            'request' => 'Do it',
            'context' => ['b' => 2, 'a' => 1],
            'external_id' => 'submission-123',
        ])->assertOk();

        $this->assertSame(1, FactoryRequest::count());
    }

    public function test_a_conflicting_submission_does_not_mutate_prior_data(): void
    {
        $this->submit([
            'request' => 'Fix the session expiration bug',
            'external_id' => 'submission-123',
        ])->assertCreated();

        $original = FactoryRequest::sole();

        $this->submit([
            'request' => 'Delete the production database',
            'external_id' => 'submission-123',
        ])->assertStatus(409);

        $this->assertSame(1, FactoryRequest::count());

        $reloaded = FactoryRequest::sole();
        $this->assertSame($original->id, $reloaded->id);
        $this->assertSame('Fix the session expiration bug', $reloaded->originalRequest());
        $this->assertSame($original->payload_hash, $reloaded->payload_hash);
    }

    public function test_unidentified_submissions_are_not_deduplicated(): void
    {
        // Documented behaviour: without an external ID two deliveries of the
        // same content are two distinct requests.
        $envelope = ['request' => 'Fix the session expiration bug'];

        $this->submit($envelope)->assertCreated();
        $this->submit($envelope)->assertCreated();

        $this->assertSame(2, FactoryRequest::count());
    }
}
