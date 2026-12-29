<?php

namespace Tests\Feature\Intake;

use App\Intake\ImmutablePayloadException;
use App\Jobs\QualifyFactoryRequest;
use App\Jobs\RecordIncomingFactoryRequest;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\Qualification\RequestQualificationAgent;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Repository targeting at intake.
 *
 * Every newly admitted request names one registered, enabled, previously
 * verified repository and is recorded against one effective Git reference.
 * These tests pin down what is admitted, what is refused, what the refusal
 * leaves behind — nothing — and that admission is decided from the registry
 * alone: no GitHub, no Git, no Docker, no AI.
 */
class RepositoryTargetingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('factory.intake.token', 'test-token');
    }

    /*
    |--------------------------------------------------------------------------
    | Admission
    |--------------------------------------------------------------------------
    */

    public function test_it_admits_a_request_against_an_enabled_and_verified_repository(): void
    {
        $repository = $this->availableRepository();

        $response = $this->submit([
            'repository_id' => $repository->id,
            'request' => 'Fix the qualification timeout bug',
        ])->assertCreated();

        $response->assertJson([
            'repository_id' => $repository->id,
            'target_ref' => 'main',
            'status' => 'received',
        ]);

        $recorded = FactoryRequest::sole();

        $this->assertSame($repository->id, $recorded->repository_id);
        $this->assertSame('main', $recorded->target_ref);
        $this->assertTrue($recorded->repository->is($repository));
    }

    #[DataProvider('unavailableRepositories')]
    public function test_it_refuses_a_request_against_an_unavailable_repository(
        string $state,
        string $reason,
    ): void {
        Queue::fake();

        $repository = match ($state) {
            'disabled' => Repository::factory()->verified()->create(),
            'unverified' => Repository::factory()->enabled()->create(),
            'uncredentialled' => Repository::factory()->enabled()->verified()->withoutCredentials()->create(),
        };

        $response = $this->submit([
            'repository_id' => $repository->id,
            'request' => 'Fix the qualification timeout bug',
        ]);

        $response->assertStatus(422)->assertJson(['reason' => $reason]);
        $this->assertNotEmpty($response->json('errors.repository_id'));

        $this->assertSame(0, FactoryRequest::count());
        Queue::assertNothingPushed();
    }

    public static function unavailableRepositories(): array
    {
        return [
            'disabled' => ['disabled', 'repository_disabled'],
            'never verified' => ['unverified', 'repository_not_verified'],
            'no stored credential' => ['uncredentialled', 'repository_has_no_credentials'],
        ];
    }

    public function test_it_refuses_a_request_against_an_unknown_repository(): void
    {
        Queue::fake();

        $response = $this->submit([
            'repository_id' => '01MAZS6N2DV7AYRV7DTE7RMKFW',
            'request' => 'Fix the qualification timeout bug',
        ]);

        $response->assertStatus(422)->assertJson(['reason' => 'repository_not_registered']);

        $this->assertSame(0, FactoryRequest::count());
        Queue::assertNothingPushed();
    }

    /**
     * A repository disabled after it was verified is refused for being
     * disabled: verification history is not an entitlement.
     */
    public function test_disabling_a_repository_prevents_admission_of_new_work(): void
    {
        $repository = $this->availableRepository();

        $this->submit(['repository_id' => $repository->id, 'request' => 'The first request'])->assertCreated();

        $this->assertTrue($repository->applyAdministrativeChange(['enabled' => false]));

        $this->submit(['repository_id' => $repository->id, 'request' => 'The second request'])
            ->assertStatus(422)
            ->assertJson(['reason' => 'repository_disabled']);

        // The request admitted while it was enabled is untouched: disabling
        // withdraws the repository from new work, it does not revoke old work.
        $recorded = FactoryRequest::sole();
        $this->assertSame($repository->id, $recorded->repository_id);
        $this->assertSame('The first request', $recorded->originalRequest());
    }

    /**
     * Verification is a point-in-time statement, and admission treats it as
     * one. A repository whose registration has moved on since — a replaced
     * credential, say, which increments the revision — is still available.
     */
    public function test_a_past_verification_is_sufficient_however_old_the_registration_is(): void
    {
        $repository = Repository::factory()->enabled()->verified(at: '2026-01-01 09:00:00')->create();

        $this->assertTrue($repository->applyAdministrativeChange(['access_token' => 'github_pat_replaced']));
        $this->assertSame(2, $repository->fresh()->revision);

        $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])->assertCreated();
    }

    public function test_an_admission_failure_discloses_nothing_about_the_installation(): void
    {
        $repository = Repository::factory()->verified()->create([
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $body = $this->submit([
            'repository_id' => $repository->id,
            'request' => 'Fix the qualification timeout bug',
        ])->assertStatus(422)->getContent();

        $this->assertStringNotContainsString('github_pat_supersecretcredential', $body);
        $this->assertStringNotContainsString($repository->name, $body);
        $this->assertStringNotContainsString($repository->clone_url, $body);
        $this->assertStringNotContainsString('test-token', $body);
    }

    /*
    |--------------------------------------------------------------------------
    | The effective reference
    |--------------------------------------------------------------------------
    */

    public function test_an_omitted_reference_means_the_registered_default_branch(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['default_branch' => 'trunk']);

        $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])
            ->assertCreated()
            ->assertJson(['target_ref' => 'trunk']);

        $recorded = FactoryRequest::sole();

        $this->assertSame('trunk', $recorded->target_ref);

        // The default branch is where the effective reference came from, not
        // part of what the caller submitted.
        $this->assertNull($recorded->submittedRef());
        $this->assertArrayNotHasKey('ref', $recorded->payload);
    }

    #[DataProvider('supportedReferences')]
    public function test_it_records_an_explicitly_supplied_reference(string $ref): void
    {
        $repository = $this->availableRepository();

        $this->submit(['repository_id' => $repository->id, 'ref' => $ref, 'request' => 'Fix the bug'])
            ->assertCreated()
            ->assertJson(['target_ref' => $ref]);

        $recorded = FactoryRequest::sole();

        $this->assertSame($ref, $recorded->target_ref);
        $this->assertSame($ref, $recorded->submittedRef());
    }

    public static function supportedReferences(): array
    {
        return [
            'branch' => ['main'],
            'namespaced branch' => ['feature/widget'],
            'tag' => ['v1.0.0'],
            'full commit id' => ['78e622c42cb2e1cfee2493830f42387a2f0ea0fe'],
        ];
    }

    #[DataProvider('unusableReferences')]
    public function test_it_refuses_an_unusable_reference_without_falling_back(string $ref): void
    {
        $repository = $this->availableRepository();

        $response = $this->submit([
            'repository_id' => $repository->id,
            'ref' => $ref,
            'request' => 'Fix the bug',
        ]);

        $response->assertStatus(422);
        $this->assertNotEmpty($response->json('errors.ref'));

        // Emphatically not recorded against the default branch instead.
        $this->assertSame(0, FactoryRequest::count());
    }

    public static function unusableReferences(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'leading option' => ['--upload-pack=evil'],
            'revision expression' => ['main~2'],
            'parent expression' => ['HEAD^'],
            'range' => ['main..develop'],
            'reflog expression' => ['main@{yesterday}'],
            'glob' => ['refs/heads/*'],
            'trailing slash' => ['feature/'],
            'lock suffix' => ['main.lock'],
            'too long' => [str_repeat('a', 256)],
        ];
    }

    /**
     * The one case where a reference problem is the repository's: a
     * registration whose default branch is not a usable reference cannot
     * supply one, and the caller is told to supply its own.
     */
    public function test_an_unusable_registered_default_branch_is_an_admission_failure(): void
    {
        $repository = $this->availableRepository();
        $repository->applyAdministrativeChange(['default_branch' => '']);

        $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])
            ->assertStatus(422)
            ->assertJson(['reason' => 'repository_default_branch_unusable']);

        $this->submit(['repository_id' => $repository->id, 'ref' => 'main', 'request' => 'Fix the bug'])
            ->assertCreated()
            ->assertJson(['target_ref' => 'main']);
    }

    public function test_a_later_default_branch_change_does_not_retarget_a_recorded_request(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['default_branch' => 'main']);

        $id = $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])
            ->assertCreated()
            ->json('id');

        $this->assertTrue($repository->applyAdministrativeChange(['default_branch' => 'trunk']));

        $this->assertSame('main', FactoryRequest::findOrFail($id)->target_ref);
    }

    /*
    |--------------------------------------------------------------------------
    | Immutability
    |--------------------------------------------------------------------------
    */

    public function test_the_recorded_target_is_immutable(): void
    {
        $request = FactoryRequest::factory()->create();
        $other = $this->availableRepository();

        foreach (['repository_id' => $other->id, 'target_ref' => 'develop'] as $attribute => $value) {
            $fresh = $request->fresh();
            $fresh->{$attribute} = $value;

            try {
                $fresh->save();
                $this->fail("Changing [{$attribute}] should have been refused.");
            } catch (ImmutablePayloadException) {
                // Expected.
            }
        }

        $request->refresh();

        $this->assertNotSame($other->id, $request->repository_id);
        $this->assertSame('main', $request->target_ref);
    }

    public function test_the_submitted_target_is_preserved_in_the_original_payload(): void
    {
        $repository = $this->availableRepository();

        $this->submit([
            'repository_id' => $repository->id,
            'ref' => 'release/2.1',
            'request' => 'Fix the bug',
            'context' => ['description' => 'Further detail'],
        ])->assertCreated();

        $recorded = FactoryRequest::sole();

        $this->assertSame([
            'repository_id' => $repository->id,
            'ref' => 'release/2.1',
            'request' => 'Fix the bug',
            'context' => ['description' => 'Further detail'],
        ], $recorded->payload);

        $this->assertSame($repository->id, $recorded->submittedRepositoryId());
        $this->assertSame('release/2.1', $recorded->submittedRef());
    }

    public function test_the_payload_never_carries_repository_credentials_or_metadata(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create([
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])->assertCreated();

        $payload = json_encode(FactoryRequest::sole()->payload);

        $this->assertStringNotContainsString('github_pat_supersecretcredential', (string) $payload);
        $this->assertStringNotContainsString($repository->clone_url, (string) $payload);
        $this->assertStringNotContainsString($repository->name, (string) $payload);
    }

    /*
    |--------------------------------------------------------------------------
    | Idempotence across targets
    |--------------------------------------------------------------------------
    */

    public function test_a_repeat_submission_with_an_identical_target_is_recognised(): void
    {
        $repository = $this->availableRepository();

        $envelope = [
            'repository_id' => $repository->id,
            'ref' => 'main',
            'request' => 'Fix the bug',
            'external_id' => 'submission-123',
        ];

        $first = $this->submit($envelope)->assertCreated();
        $second = $this->submit($envelope)->assertOk();

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame($first->json('target_ref'), $second->json('target_ref'));
        $this->assertSame(1, FactoryRequest::count());
    }

    #[DataProvider('changedTargets')]
    public function test_a_reused_submission_id_with_a_different_target_is_a_conflict(string $field): void
    {
        $repository = $this->availableRepository();
        $another = $this->availableRepository();

        $envelope = [
            'repository_id' => $repository->id,
            'ref' => 'main',
            'request' => 'Fix the bug',
            'external_id' => 'submission-123',
        ];

        $this->submit($envelope)->assertCreated();

        $changed = match ($field) {
            'repository_id' => ['repository_id' => $another->id],
            'ref' => ['ref' => 'develop'],
            'dropped ref' => array_diff_key($envelope, ['ref' => null]),
        };

        $this->submit($field === 'dropped ref' ? $changed : [...$envelope, ...$changed])
            ->assertStatus(409);

        $recorded = FactoryRequest::sole();

        $this->assertSame($repository->id, $recorded->repository_id);
        $this->assertSame('main', $recorded->target_ref);
    }

    public static function changedTargets(): array
    {
        return [
            'another repository' => ['repository_id'],
            'another reference' => ['ref'],
            'the reference dropped' => ['dropped ref'],
        ];
    }

    /**
     * The effective reference is derived, so it is not what identity is made
     * of: an administrator moving the default branch must not turn an
     * unchanged repeat submission into a conflict.
     */
    public function test_a_default_branch_change_does_not_make_a_repeat_submission_conflict(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['default_branch' => 'main']);

        $envelope = [
            'repository_id' => $repository->id,
            'request' => 'Fix the bug',
            'external_id' => 'submission-123',
        ];

        $this->submit($envelope)->assertCreated()->assertJson(['target_ref' => 'main']);

        $repository->applyAdministrativeChange(['default_branch' => 'trunk']);

        $this->submit($envelope)->assertOk()->assertJson(['target_ref' => 'main']);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame('main', FactoryRequest::sole()->target_ref);
    }

    /**
     * A duplicate is answered from the record, before admission is consulted at
     * all: the request exists, and what the registry says today cannot unmake
     * it.
     */
    public function test_a_duplicate_submission_is_recognised_after_the_repository_is_disabled(): void
    {
        $repository = $this->availableRepository();

        $envelope = [
            'repository_id' => $repository->id,
            'request' => 'Fix the bug',
            'external_id' => 'submission-123',
        ];

        $this->submit($envelope)->assertCreated();

        $before = FactoryRequest::sole()->getAttributes();

        $repository->applyAdministrativeChange(['enabled' => false]);

        DB::table('jobs')->delete();

        $this->submit($envelope)->assertOk()->assertJson([
            'repository_id' => $repository->id,
            'target_ref' => 'main',
        ]);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame($before, FactoryRequest::sole()->getAttributes());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Queue parity
    |--------------------------------------------------------------------------
    */

    public function test_queued_intake_admits_and_targets_exactly_as_http_does(): void
    {
        $repository = $this->availableRepository();

        $envelope = [
            'repository_id' => $repository->id,
            'ref' => 'release/2.1',
            'request' => 'Fix the bug',
        ];

        $this->submit($envelope)->assertCreated();
        RecordIncomingFactoryRequest::dispatchSync($envelope);

        [$viaHttp, $viaQueue] = FactoryRequest::orderBy('id')->get()->all();

        $this->assertSame($viaHttp->repository_id, $viaQueue->repository_id);
        $this->assertSame($viaHttp->target_ref, $viaQueue->target_ref);
        $this->assertSame($viaHttp->payload, $viaQueue->payload);
        $this->assertSame($viaHttp->payload_hash, $viaQueue->payload_hash);
    }

    /**
     * An administrative rejection is permanent for that submission. The queue
     * does not hold the message waiting for a sysadmin: whoever resolves the
     * repository's state submits the work again.
     */
    #[DataProvider('unavailableRepositories')]
    public function test_queued_intake_fails_an_unavailable_repository_permanently(
        string $state,
        string $reason,
    ): void {
        $repository = match ($state) {
            'disabled' => Repository::factory()->verified()->create(),
            'unverified' => Repository::factory()->enabled()->create(),
            'uncredentialled' => Repository::factory()->enabled()->verified()->withoutCredentials()->create(),
        };

        $job = new RecordIncomingFactoryRequest([
            'repository_id' => $repository->id,
            'request' => 'Fix the bug',
        ]);

        $this->assertJobFailed($job);

        $this->assertSame(0, FactoryRequest::count());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_queued_intake_fails_an_unknown_repository_permanently(): void
    {
        $job = new RecordIncomingFactoryRequest([
            'repository_id' => '01MAZS6N2DV7AYRV7DTE7RMKFW',
            'request' => 'Fix the bug',
        ]);

        $this->assertJobFailed($job);

        $this->assertSame(0, FactoryRequest::count());
    }

    /**
     * Redelivery of an accepted submission still records one request, and the
     * second delivery does not re-admit, re-target or reschedule it.
     */
    public function test_redelivery_of_a_targeted_submission_records_one_request(): void
    {
        $repository = $this->availableRepository();

        $job = new RecordIncomingFactoryRequest([
            'repository_id' => $repository->id,
            'ref' => 'main',
            'request' => 'Fix the bug',
        ]);

        app()->call([$job, 'handle']);

        $before = FactoryRequest::sole()->getAttributes();

        $repository->applyAdministrativeChange(['enabled' => false]);

        app()->call([$job, 'handle']);

        $this->assertSame(1, FactoryRequest::count());
        $this->assertSame($before, FactoryRequest::sole()->getAttributes());
    }

    /** The message carries an ID, never a model and never a credential. */
    public function test_a_queued_submission_serialises_no_repository_model_or_credential(): void
    {
        Queue::fake();

        $repository = Repository::factory()->enabled()->verified()->create([
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        RecordIncomingFactoryRequest::dispatch([
            'repository_id' => $repository->id,
            'request' => 'Fix the bug',
        ]);

        Queue::assertPushed(RecordIncomingFactoryRequest::class, function ($job) use ($repository): bool {
            $serialised = serialize($job);

            return str_contains($serialised, $repository->id)
                && ! str_contains($serialised, 'github_pat_supersecretcredential')
                && ! str_contains($serialised, $repository->clone_url)
                && ! str_contains($serialised, Repository::class);
        });
    }

    /*
    |--------------------------------------------------------------------------
    | What intake does not do
    |--------------------------------------------------------------------------
    */

    /**
     * Admission reads the registry and nothing else: no "gh", no "git", no
     * "docker", no "devcontainer" — and no AI, which the agent fake asserts.
     */
    public function test_admission_runs_no_subprocess_and_calls_no_provider(): void
    {
        Process::preventStrayProcesses();
        Process::fake();

        RequestQualificationAgent::fake([]);

        $repository = $this->availableRepository();

        $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])->assertCreated();

        $this->submit(['repository_id' => '01MAZS6N2DV7AYRV7DTE7RMKFW', 'request' => 'Fix the bug'])
            ->assertStatus(422);

        Process::assertNothingRan();
        RequestQualificationAgent::assertNeverPrompted();
    }

    /** A rejected submission leaves no request and no qualification job. */
    public function test_a_rejected_submission_creates_no_request_and_no_qualification_job(): void
    {
        $disabled = Repository::factory()->verified()->create();

        $this->submit(['repository_id' => $disabled->id, 'request' => 'Fix the bug'])->assertStatus(422);

        $this->assertSame(0, FactoryRequest::count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /** Intake settles which reference to ask for; it resolves no commit. */
    public function test_intake_records_a_reference_rather_than_a_resolved_commit(): void
    {
        $repository = $this->availableRepository();

        $this->submit(['repository_id' => $repository->id, 'ref' => 'main', 'request' => 'Fix the bug'])
            ->assertCreated();

        $recorded = FactoryRequest::sole();

        $this->assertSame('main', $recorded->target_ref);

        // The column exists — workspace preparation fills it in — and intake
        // leaves it alone: a reference is what was asked for, and the commit it
        // resolves to is a fact about a checkout that does not exist yet.
        $this->assertNull($recorded->source_commit);
        $this->assertNull($recorded->workspace_id);
    }

    /** A repository that is deleted cannot take its historical requests with it. */
    public function test_repository_deletion_does_not_cascade_into_recorded_requests(): void
    {
        $repository = $this->availableRepository();

        $this->submit(['repository_id' => $repository->id, 'request' => 'Fix the bug'])->assertCreated();

        try {
            $repository->delete();
            $this->fail('Deleting a repository with recorded requests should have been refused.');
        } catch (QueryException) {
            // Expected: the foreign key restricts the deletion.
        }

        $this->assertSame(1, FactoryRequest::count());
        $this->assertNotNull(FactoryRequest::sole()->repository_id);
    }

    /*
    |--------------------------------------------------------------------------
    | Historical requests
    |--------------------------------------------------------------------------
    */

    /**
     * A request recorded before targeting became mandatory, written the way the
     * migration leaves one: both targeting columns null, everything else as it
     * was. Nothing about intake rewrites, requalifies or reschedules it.
     */
    public function test_a_historical_untargeted_request_is_preserved_intact(): void
    {
        $payload = ['request' => 'Fix the session expiration bug', 'context' => ['note' => 'recorded earlier']];

        $id = (string) Str::ulid();

        DB::table('factory_requests')->insert([
            'id' => $id,
            'external_id' => 'submission-legacy',
            'submission_id' => null,
            'repository_id' => null,
            'target_ref' => null,
            'payload' => (string) json_encode($payload),
            'payload_hash' => hash('sha256', 'legacy'),
            'status' => 'denied',
            'strategy' => null,
            'qualification_result' => (string) json_encode([
                'accepted' => false,
                'strategy' => null,
                'reason' => 'The request contains multiple independent objectives.',
            ]),
            'created_at' => '2026-12-26 09:14:02',
            'updated_at' => '2026-12-26 09:14:11',
        ]);

        $before = FactoryRequest::findOrFail($id)->getAttributes();

        // New work against a repository does not disturb it.
        $this->submit([
            'repository_id' => $this->availableRepository()->id,
            'request' => 'Fix the bug',
        ])->assertCreated();

        $historical = FactoryRequest::findOrFail($id);

        $this->assertSame($before, $historical->getAttributes());
        $this->assertSame($payload, $historical->payload);
        $this->assertNull($historical->repository_id);
        $this->assertNull($historical->target_ref);
        $this->assertFalse($historical->hasTarget());
        $this->assertSame(
            'The request contains multiple independent objectives.',
            $historical->qualification_result['reason'],
        );
    }

    private function availableRepository(): Repository
    {
        return Repository::factory()->enabled()->verified()->create();
    }

    /** @param array<string, mixed> $envelope */
    private function submit(array $envelope): TestResponse
    {
        return $this->postJson('/api/factory-requests', $envelope, [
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

        $this->assertNothingQueuedForQualification();
    }

    private function assertNothingQueuedForQualification(): void
    {
        $this->assertSame(
            0,
            DB::table('jobs')->where('payload', 'like', '%'.QualifyFactoryRequest::class.'%')->count(),
        );
    }
}
