<?php

namespace Tests\Feature\Status;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Jobs\QualifyFactoryRequest;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\Qualification\RequestQualificationAgent;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Exceptions\AiException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\TargetsARepository;
use Tests\TestCase;

/**
 * GET /api/factory-requests/{id} — reading the state of a submitted request.
 *
 * The endpoint is a window onto the persisted row and nothing more: these
 * tests pin down both what it reports for each lifecycle status and that
 * reading never moves a request or starts any work.
 */
class FactoryRequestStatusTest extends TestCase
{
    use RefreshDatabase, TargetsARepository;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('factory.intake.token', 'test-token');
    }

    public function test_a_caller_can_submit_a_request_and_then_read_its_status(): void
    {
        $submission = $this->postJson('/api/factory-requests', $this->targeted([
            'request' => 'Fix the session expiration bug',
            'context' => ['description' => 'Sessions expire an hour early.'],
            'external_id' => 'submission-123',
        ]), ['Authorization' => 'Bearer test-token'])->assertCreated();

        $response = $this->read($submission->json('id'))->assertOk();

        $response->assertJson([
            'id' => $submission->json('id'),
            'external_id' => 'submission-123',
            'repository_id' => $this->registeredRepository()->id,
            'target_ref' => 'main',
            'status' => 'received',
            'strategy' => null,
            'qualification_result' => null,
            'execution_received_at' => null,
        ]);

        $this->assertNotNull($response->json('created_at'));
        $this->assertNotNull($response->json('updated_at'));
    }

    public function test_it_reports_a_request_that_is_being_qualified(): void
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualifying,
            'qualification_claim_id' => 'claim-abc',
            'qualification_started_at' => now(),
        ]);

        $this->read($request->id)->assertOk()->assertJson([
            'status' => 'qualifying',
            'strategy' => null,
            'qualification_result' => null,
        ]);
    }

    public function test_it_reports_a_qualified_request_with_its_strategy(): void
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => [
                'accepted' => true,
                'strategy' => QualificationStrategy::FixBug->value,
                'reason' => 'The request falls within exactly one supported strategy.',
            ],
        ]);

        $this->read($request->id)->assertOk()->assertJson([
            'status' => 'qualified',
            'strategy' => 'FixBug',
            'qualification_result' => [
                'accepted' => true,
                'strategy' => 'FixBug',
                'reason' => 'The request falls within exactly one supported strategy.',
            ],
        ]);
    }

    public function test_it_reports_a_denied_request_and_its_reason(): void
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Denied,
            'strategy' => null,
            'qualification_result' => [
                'accepted' => false,
                'strategy' => null,
                'reason' => 'The request contains multiple independent objectives.',
            ],
        ]);

        $response = $this->read($request->id)->assertOk();

        $response->assertJson(['status' => 'denied', 'strategy' => null]);
        $this->assertFalse($response->json('qualification_result.accepted'));
        $this->assertSame(
            'The request contains multiple independent objectives.',
            $response->json('qualification_result.reason'),
        );
    }

    public function test_it_reports_a_failed_request_with_a_safe_failure_summary(): void
    {
        // Recorded the way the job records it, so the representation is tested
        // against real failure data rather than a hand-written shape.
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Received,
        ]);

        $job = new QualifyFactoryRequest($request->id);
        $request->claimForQualification($job->claimId, 900);
        $job->failed(new \RuntimeException('Bearer sk-secret-token leaked in here'));

        $response = $this->read($request->id)->assertOk();

        $response->assertJson([
            'status' => 'failed',
            'strategy' => null,
            'qualification_result' => [
                'accepted' => null,
                'strategy' => null,
                'failure' => ['type' => 'RuntimeException'],
            ],
        ]);

        $body = $response->getContent();

        $this->assertStringNotContainsString('sk-secret-token', $body);
        $this->assertStringNotContainsString('RuntimeException.php', $body);
        $this->assertArrayHasKey('attempts', $response->json('qualification_result.failure'));
    }

    public function test_a_failure_summary_served_over_the_api_quotes_no_provider_detail(): void
    {
        $request = FactoryRequest::factory()->create(['status' => FactoryRequestStatus::Received]);

        $job = new QualifyFactoryRequest($request->id);
        $request->claimForQualification($job->claimId, 900);

        // An SDK exception whose message quotes the provider's response.
        $job->failed(new AiException(
            'openai said: {"error":{"message":"bad key sk-live-9f3 for prompt: deploy token hunter2"}}',
        ));

        $response = $this->read($request->id)->assertOk();
        $body = $response->getContent();

        $this->assertSame('AiException', $response->json('qualification_result.failure.type'));
        $this->assertStringNotContainsString('sk-live-9f3', $body);
        $this->assertStringNotContainsString('hunter2', $body);
        $this->assertStringNotContainsString('error', strtolower($response->json('qualification_result.failure.message')));
    }

    #[DataProvider('everyStatus')]
    public function test_it_represents_every_supported_status(string $status): void
    {
        $request = FactoryRequest::factory()->create(['status' => $status]);

        $this->read($request->id)->assertOk()->assertJson(['status' => $status]);
    }

    public static function everyStatus(): array
    {
        return array_map(
            static fn (FactoryRequestStatus $status) => [$status->value],
            array_column(FactoryRequestStatus::cases(), null, 'name'),
        );
    }

    public function test_it_never_exposes_the_payload_or_internal_identifiers(): void
    {
        $request = FactoryRequest::factory()->create([
            'payload' => ['request' => 'Fix the session expiration bug', 'context' => ['secret_note' => 'xyzzy']],
            'submission_id' => 'submission-internal',
            'status' => FactoryRequestStatus::Qualifying,
            'qualification_claim_id' => 'claim-internal',
            'qualification_started_at' => now(),
        ]);

        $response = $this->read($request->id)->assertOk();

        $this->assertSame([
            'id',
            'external_id',
            'repository_id',
            'target_ref',
            'status',
            'strategy',
            'qualification_result',
            'workspace_id',
            'source_commit',
            'working_branch',
            'execution_received_at',
            'workspace_prepared_at',
            'execution_failure',
            'strategy_started_at',
            'strategy_finished_at',
            'strategy_duration_ms',
            'strategy_result',
            'created_at',
            'updated_at',
        ], array_keys($response->json()));

        $body = $response->getContent();

        $this->assertStringNotContainsString('xyzzy', $body);
        $this->assertStringNotContainsString('claim-internal', $body);
        $this->assertStringNotContainsString('submission-internal', $body);
        $this->assertStringNotContainsString($request->payload_hash, $body);
    }

    /**
     * The persisted association and effective reference, and nothing else of
     * the repository: no name, no clone URL, no credential, no verification
     * record and no environment configuration.
     */
    public function test_it_reports_the_target_without_exposing_the_repository(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create([
            'name' => 'acme/private-application',
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $request = FactoryRequest::factory()->create([
            'repository_id' => $repository->id,
            'target_ref' => 'release/2.1',
        ]);

        $response = $this->read($request->id)->assertOk();

        $response->assertJson([
            'repository_id' => $repository->id,
            'target_ref' => 'release/2.1',
        ]);

        $body = $response->getContent();

        $this->assertStringNotContainsString('github_pat_supersecretcredential', $body);
        $this->assertStringNotContainsString('acme/private-application', $body);
        $this->assertStringNotContainsString($repository->clone_url, $body);
    }

    /**
     * The reference is the one settled at admission, not whatever the
     * repository's default branch happens to be when the status is read.
     */
    public function test_it_does_not_substitute_the_repositorys_current_default_branch(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['default_branch' => 'main']);

        $request = FactoryRequest::factory()->create([
            'repository_id' => $repository->id,
            'target_ref' => 'main',
        ]);

        $repository->applyAdministrativeChange(['default_branch' => 'trunk']);

        $this->read($request->id)->assertOk()->assertJson(['target_ref' => 'main']);
    }

    public function test_a_historical_untargeted_request_is_represented_without_errors(): void
    {
        $request = FactoryRequest::factory()->untargeted()->create();

        $this->read($request->id)->assertOk()->assertJson([
            'id' => $request->id,
            'repository_id' => null,
            'target_ref' => null,
            'status' => 'received',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace preparation
    |--------------------------------------------------------------------------
    */

    public function test_it_reports_a_request_whose_environment_is_being_prepared(): void
    {
        $request = $this->preparing();

        $this->read($request->id)->assertOk()->assertJson([
            'status' => 'preparing',
            'strategy' => 'FixBug',
            'workspace_id' => $request->workspace_id,
            'working_branch' => 'factory/'.$request->workspace_id,
            'source_commit' => null,
            'workspace_prepared_at' => null,
            'execution_failure' => null,
        ]);
    }

    public function test_it_reports_a_prepared_request_with_its_commit_and_working_branch(): void
    {
        $request = $this->preparing();

        $request->recordAcquiredSource($request->workspace_id, str_repeat('a1b2', 10));
        $request->recordPreparedWorkspace($request->workspace_id, FactoryRequest::environmentOf($this->environment($request)));

        $response = $this->read($request->id)->assertOk();

        $response->assertJson([
            'status' => 'prepared',
            'workspace_id' => $request->workspace_id,
            'source_commit' => str_repeat('a1b2', 10),
            'working_branch' => 'factory/'.$request->workspace_id,
            // The qualification decision is exactly as qualification left it.
            'strategy' => 'FixBug',
            'qualification_result' => ['accepted' => true, 'strategy' => 'FixBug'],
        ]);

        $this->assertNotNull($response->json('workspace_prepared_at'));
    }

    /**
     * Prepared says an environment was acquired. The response must not read as
     * though the requested engineering objective has been achieved — there is
     * no result, and no outcome claimed anywhere in it.
     */
    public function test_a_prepared_request_reports_no_engineering_result(): void
    {
        $request = $this->preparing();
        $request->recordAcquiredSource($request->workspace_id, str_repeat('a1b2', 10));
        $request->recordPreparedWorkspace($request->workspace_id, FactoryRequest::environmentOf($this->environment($request)));

        $body = $this->read($request->id)->assertOk()->json();

        foreach (['result', 'outcome', 'completed_at', 'pull_request', 'changes'] as $absent) {
            $this->assertArrayNotHasKey($absent, $body);
        }

        foreach (['strategy_started_at', 'strategy_finished_at', 'strategy_duration_ms', 'strategy_result'] as $unset) {
            $this->assertNull($body[$unset], $unset);
        }
    }

    /**
     * The host filesystem, the container and the retained subprocess output
     * are all operator-facing. The record holds them; the response does not.
     */
    public function test_it_never_exposes_host_paths_container_identity_or_diagnostics(): void
    {
        $request = $this->preparing();

        $prepared = $this->environment($request);
        $request->recordAcquiredSource($request->workspace_id, str_repeat('a1b2', 10));
        $request->recordPreparedWorkspace($request->workspace_id, FactoryRequest::environmentOf($prepared));

        $body = $this->read($request->id)->assertOk()->getContent();

        $this->assertStringNotContainsString($request->workspace_path, $body);
        $this->assertStringNotContainsString($prepared->containerId, $body);
        $this->assertStringNotContainsString($prepared->configPath, $body);
        $this->assertStringNotContainsString('vscode', $body);
        $this->assertStringNotContainsString('/workspaces/repository', $body);
        $this->assertStringNotContainsString('workspace_path', $body);
        $this->assertStringNotContainsString('workspace_environment', $body);
    }

    public function test_it_reports_a_sanitised_execution_failure(): void
    {
        $request = $this->preparing();

        $request->recordExecutionFailure($request->workspace_id, [
            'phase' => 'environment',
            'type' => 'build_failed',
            'message' => 'The development environment\'s container image could not be built.',
            'failed_at' => now()->toIso8601String(),
            'container_id' => str_repeat('f', 64),
            'diagnostics_path' => '/var/lib/factory/workspaces/X/diagnostics/provision.log',
        ]);

        $response = $this->read($request->id)->assertOk();

        $response->assertJson([
            'status' => 'failed',
            // Preparation failing is not the Factory changing its mind: the
            // acceptance and the strategy are untouched.
            'strategy' => 'FixBug',
            'qualification_result' => ['accepted' => true, 'strategy' => 'FixBug'],
            'execution_failure' => [
                'phase' => 'environment',
                'type' => 'build_failed',
            ],
        ]);

        $this->assertSame(
            ['phase', 'type', 'message', 'failed_at'],
            array_keys($response->json('execution_failure')),
        );

        $body = $response->getContent();

        $this->assertStringNotContainsString(str_repeat('f', 64), $body);
        $this->assertStringNotContainsString('/var/lib/factory', $body);
        $this->assertStringNotContainsString('provision.log', $body);
    }

    /**
     * Polling is not a trigger. Reading a `preparing` request does not check
     * on its environment, provision anything, or recover anything.
     */
    public function test_reading_a_preparing_request_touches_no_environment(): void
    {
        Process::preventStrayProcesses();
        Process::fake();

        $request = $this->preparing();
        $before = $request->fresh()->getAttributes();

        $this->read($request->id)->assertOk()->assertJson(['status' => 'preparing']);
        $this->read($request->id)->assertOk();

        $this->assertSame($before, $request->fresh()->getAttributes());

        Process::assertNothingRan();
    }

    /** A request claimed for execution, with its workspace reserved. */
    private function preparing(): FactoryRequest
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => [
                'accepted' => true,
                'strategy' => QualificationStrategy::FixBug->value,
                'reason' => 'The request falls within exactly one supported strategy.',
            ],
        ]);

        $request->claimForExecution((string) Str::ulid());
        $request->recordWorkspaceLocation($request->workspace_id, '/var/lib/factory/workspaces/'.$request->workspace_id);

        return $request;
    }

    /** A prepared environment for one request, as provisioning would report it. */
    private function environment(FactoryRequest $request): PreparedWorkspace
    {
        $workspace = new Workspace(
            id: $request->workspace_id,
            repositoryId: (string) $request->repository_id,
            path: (string) $request->workspace_path,
            repositoryPath: Workspace::repositoryPathFor((string) $request->workspace_path),
            reference: (string) $request->target_ref,
            commit: str_repeat('a1b2', 10),
            branch: (string) $request->workingBranch(),
        );

        return new PreparedWorkspace(
            workspace: $workspace,
            containerId: str_repeat('e', 64),
            containerWorkspaceFolder: '/workspaces/repository',
            remoteUser: 'vscode',
            configPath: $workspace->repositoryPath.'/.devcontainer/devcontainer.json',
            idLabels: ['factory.workspace' => $workspace->id],
            composeProject: 'factory-'.strtolower($workspace->id),
            readiness: ['the development container is running'],
        );
    }

    public function test_an_unknown_id_is_a_not_found(): void
    {
        $this->read('01ARZ3NDEKTSV4RRFFQ69G5FAV')
            ->assertNotFound()
            ->assertJson(['message' => 'No factory request exists with this ID.']);
    }

    public function test_a_malformed_id_is_a_not_found_rather_than_an_error(): void
    {
        $this->read('not-a-ulid')->assertNotFound();
    }

    public function test_it_requires_a_bearer_token(): void
    {
        $request = FactoryRequest::factory()->create();

        $this->getJson("/api/factory-requests/{$request->id}")->assertUnauthorized();

        $this->getJson("/api/factory-requests/{$request->id}", [
            'Authorization' => 'Bearer wrong-token',
        ])->assertUnauthorized();
    }

    public function test_it_refuses_access_when_no_token_is_configured(): void
    {
        config()->set('factory.intake.token', null);

        $request = FactoryRequest::factory()->create();

        $this->getJson("/api/factory-requests/{$request->id}", [
            'Authorization' => 'Bearer test-token',
        ])->assertStatus(503);
    }

    public function test_authentication_is_checked_before_the_request_is_looked_up(): void
    {
        // An unauthenticated caller must not be able to tell an existing ID
        // from a missing one.
        $this->getJson('/api/factory-requests/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertUnauthorized();
    }

    public function test_reading_a_request_changes_nothing_and_dispatches_nothing(): void
    {
        Queue::fake();
        RequestQualificationAgent::fake([]);

        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Received,
        ]);

        $before = $request->fresh()->getAttributes();

        $this->read($request->id)->assertOk();
        $this->read($request->id)->assertOk();

        $this->assertSame($before, $request->fresh()->getAttributes());
        $this->assertSame(1, FactoryRequest::count());

        Queue::assertNothingPushed();
        RequestQualificationAgent::assertNeverPrompted();
    }

    private function read(string $id): TestResponse
    {
        return $this->getJson("/api/factory-requests/{$id}", [
            'Authorization' => 'Bearer test-token',
        ]);
    }
}
