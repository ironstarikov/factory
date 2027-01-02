<?php

namespace Tests\Feature\Execution;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\Qualification\RequestQualificationAgent;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparesWorkspacesForExecution;
use Tests\TestCase;

/**
 * The execution entry point — claiming qualified work and preparing its
 * development environment.
 *
 * What these tests are about is the pipeline's side of the boundary: the
 * atomic claim, the reserved workspace identity, which repository and reference
 * were asked for, the order of the guarded writes, what the request records,
 * and what happens when any of it fails. Whether Git and the Dev Container CLI
 * do what they are asked is the Workspace Manager's own question, held to
 * account by its own tests against a real repository and a real checkout; here
 * it is stood in for by a recording double.
 *
 * The suite needs no GitHub access, no Docker, no network and no AI provider.
 */
class ExecuteFactoryRequestTest extends TestCase
{
    use PreparesWorkspacesForExecution, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareExecutionWorkspaces();
    }

    protected function tearDown(): void
    {
        $this->discardExecutionWorkspaces();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The successful path
    |--------------------------------------------------------------------------
    */

    public function test_a_qualified_request_claims_execution_and_becomes_prepared(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNotNull($request->execution_received_at);
        $this->assertNotNull($request->workspace_prepared_at);
        $this->assertNull($request->execution_failure);

        // Prepared is not done. The requested engineering objective has not
        // been attempted, and nothing on the request claims otherwise.
        $this->assertSame(QualificationStrategy::FixBug->value, $request->strategy);
        $this->assertTrue($request->qualification_result['accepted']);
    }

    public function test_it_records_the_workspace_identity_commit_and_environment(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        $request->refresh();

        $this->assertTrue(Workspace::isWorkspaceId((string) $request->workspace_id));
        $this->assertSame($this->executionWorkspaceRoot.'/'.$request->workspace_id, $request->workspace_path);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', (string) $request->source_commit);
        $this->assertSame('factory/'.$request->workspace_id, $request->workingBranch());

        $this->assertSame([
            'container_id',
            'container_workspace_folder',
            'remote_user',
            'config_path',
            'id_labels',
            'compose_project',
            'readiness',
        ], array_keys($request->workspace_environment));
    }

    /**
     * The identifier is reserved by the claim, which commits before anything
     * external happens — so the workspace the Workspace Manager is asked for
     * is the one already recorded against the request, not one it generated.
     */
    public function test_the_workspace_identity_is_reserved_before_any_external_operation(): void
    {
        $request = $this->qualifiedRequest();

        $reserved = [];

        // Captured at the moment source acquisition is asked for: the claim has
        // committed, and the row already names this workspace.
        $this->workspaces->afterCheckout = function (Workspace $workspace) use ($request, &$reserved): void {
            $row = DB::table('factory_requests')->where('id', $request->id)->first();

            $reserved = [
                'status' => $row->status,
                'workspace_id' => $row->workspace_id,
                'workspace_path' => $row->workspace_path,
                'source_commit' => $row->source_commit,
                'asked_for' => $workspace->id,
            ];
        };

        $this->runJob($request);

        $this->assertSame(FactoryRequestStatus::Preparing->value, $reserved['status']);
        $this->assertSame($reserved['workspace_id'], $reserved['asked_for']);

        // The location is recorded before the workspace exists; the commit is
        // not, because nothing has resolved one yet.
        $this->assertSame($this->executionWorkspaceRoot.'/'.$reserved['workspace_id'], $reserved['workspace_path']);
        $this->assertNull($reserved['source_commit']);
    }

    public function test_it_acquires_the_persisted_repository_at_the_persisted_reference(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['default_branch' => 'main']);

        $request = $this->qualifiedRequest([
            'repository_id' => $repository->id,
            'target_ref' => 'release/2.1',
        ]);

        // The registration moves after admission. The request does not.
        $repository->applyAdministrativeChange(['default_branch' => 'trunk']);

        $this->runJob($request);

        $this->assertSame([[
            'repository_id' => $repository->id,
            'reference' => 'release/2.1',
            'workspace_id' => $request->refresh()->workspace_id,
        ]], $this->workspaces->checkouts);
    }

    /**
     * The commit has to be durable before provisioning starts: a workspace
     * whose environment then fails must still record what was acquired.
     */
    public function test_the_source_commit_is_persisted_before_provisioning_begins(): void
    {
        $request = $this->qualifiedRequest();

        $atProvision = null;

        $this->workspaces->provisionFailure = null;
        $this->workspaces->afterProvision = function () use ($request, &$atProvision): void {
            $atProvision = DB::table('factory_requests')->where('id', $request->id)->first();
        };

        $this->runJob($request);

        $this->assertNotNull($atProvision->source_commit);
        $this->assertSame(FactoryRequestStatus::Preparing->value, $atProvision->status);
        $this->assertNull($atProvision->workspace_prepared_at);
    }

    public function test_it_leaves_the_environment_running_and_releases_nothing(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        // Nothing was released, discarded or cleaned up: the next milestone
        // consumes the environment, or an operator releases it deliberately.
        $this->assertDirectoryExists((string) $request->refresh()->workspace_path);
        $this->assertSame([$request->workspace_id], $this->allocatedWorkspaces());
    }

    /*
    |--------------------------------------------------------------------------
    | Reconstruction
    |--------------------------------------------------------------------------
    */

    public function test_a_prepared_workspace_is_reconstructable_from_the_persisted_request(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        // A different process: nothing but the row.
        $reloaded = FactoryRequest::findOrFail($request->id);

        $prepared = $reloaded->preparedWorkspace();
        $workspace = $reloaded->acquiredWorkspace();

        $this->assertNotNull($prepared);
        $this->assertSame($reloaded->workspace_id, $prepared->workspaceId());
        $this->assertSame($this->workspaces->containerId, $prepared->containerId);
        $this->assertSame('/workspaces/repository', $prepared->containerWorkspaceFolder);
        $this->assertSame('vscode', $prepared->remoteUser);
        $this->assertSame('factory-'.strtolower((string) $reloaded->workspace_id), $prepared->composeProject);

        $this->assertSame($reloaded->source_commit, $workspace->commit);
        $this->assertSame($reloaded->workspace_path, $workspace->path);
        $this->assertSame($reloaded->workspace_path.'/repository', $workspace->repositoryPath);
        $this->assertSame('factory/'.$reloaded->workspace_id, $workspace->branch);
        $this->assertSame($reloaded->repository_id, $workspace->repositoryId);
        $this->assertSame($reloaded->target_ref, $workspace->reference);
    }

    /**
     * Reconstruction uses what was recorded, and asks nobody anything. A
     * repository whose default branch has since moved does not change what the
     * reconstructed workspace describes, and no new workspace is allocated.
     */
    public function test_reconstruction_neither_re_reads_the_registry_nor_allocates_anything(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create(['default_branch' => 'main']);
        $request = $this->qualifiedRequest(['repository_id' => $repository->id, 'target_ref' => 'main']);

        $this->runJob($request);

        $repository->applyAdministrativeChange(['default_branch' => 'trunk']);

        $workspace = FactoryRequest::findOrFail($request->id)->acquiredWorkspace();

        $this->assertSame('main', $workspace->reference);
        $this->assertSame($request->refresh()->workspace_id, $workspace->id);
        $this->assertSame([$request->workspace_id], $this->allocatedWorkspaces());
    }

    public function test_an_unprepared_request_reconstructs_no_environment(): void
    {
        $request = $this->qualifiedRequest();

        $this->assertNull($request->acquiredWorkspace());
        $this->assertNull($request->preparedWorkspace());

        // Claimed, with a workspace reserved, but nothing acquired yet.
        $request->claimForExecution('01JF8Z4K3M7Q0X9V2T6B5N1C4D');

        $this->assertNull($request->acquiredWorkspace());
        $this->assertNull($request->preparedWorkspace());
    }

    /*
    |--------------------------------------------------------------------------
    | Ineligible and mis-dispatched deliveries
    |--------------------------------------------------------------------------
    */

    #[DataProvider('ineligibleRequests')]
    public function test_it_refuses_a_request_that_is_not_accepted_qualified_work(array $attributes): void
    {
        $request = $this->qualifiedRequest();
        $request->forceFill($attributes)->saveQuietly();

        $this->runJob($request);

        $request->refresh();

        $this->assertNull($request->execution_received_at);
        $this->assertNull($request->workspace_id);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame([], $this->allocatedWorkspaces());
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
            'preparing' => [['status' => FactoryRequestStatus::Preparing->value]],
            'prepared' => [['status' => FactoryRequestStatus::Prepared->value]],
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
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame([], $this->allocatedWorkspaces());
    }

    /**
     * A historical request whose handover the previous placeholder entry point
     * already consumed. It carries a receipt and no workspace, and it must not
     * be picked up and prepared behind an operator's back.
     */
    public function test_a_historical_consumed_execution_receipt_is_not_prepared(): void
    {
        $request = $this->qualifiedRequest();
        $request->forceFill(['execution_received_at' => now()->subMonth()])->saveQuietly();

        $this->runJob($request);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Qualified, $request->status);
        $this->assertNull($request->workspace_id);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame([], $this->allocatedWorkspaces());
    }

    /*
    |--------------------------------------------------------------------------
    | Duplicate and concurrent deliveries
    |--------------------------------------------------------------------------
    */

    public function test_a_duplicate_delivery_allocates_no_second_workspace(): void
    {
        $request = $this->qualifiedRequest();

        $job = new ExecuteFactoryRequest($request->id);

        app()->call([$job, 'handle']);

        $first = $request->refresh()->getAttributes();

        $this->travel(5)->minutes();

        // The very same message, delivered again, and then a fresh dispatch of
        // the same work.
        app()->call([$job, 'handle']);
        $this->runJob($request);

        $request->refresh();

        $this->assertSame($first['workspace_id'], $request->workspace_id);
        $this->assertSame($first['source_commit'], $request->source_commit);
        $this->assertSame($first['execution_received_at'], $request->getAttributes()['execution_received_at']);
        $this->assertSame($first['workspace_prepared_at'], $request->getAttributes()['workspace_prepared_at']);

        // One checkout, one provisioning, one workspace directory.
        $this->assertCount(1, $this->workspaces->checkouts);
        $this->assertCount(1, $this->workspaces->provisioned);
        $this->assertSame([$request->workspace_id], $this->allocatedWorkspaces());
    }

    /**
     * Two deliveries racing for the same qualified request. The claim is a
     * conditional UPDATE, so exactly one wins; the loser does nothing at all,
     * and in particular does not allocate the workspace it had reserved.
     */
    public function test_concurrent_execution_claims_produce_exactly_one_workspace(): void
    {
        $request = $this->qualifiedRequest();

        $first = new ExecuteFactoryRequest($request->id);
        $second = new ExecuteFactoryRequest($request->id);

        $this->assertNotSame($first->workspaceId, $second->workspaceId);

        $this->assertTrue($request->claimForExecution($first->workspaceId));
        $this->assertFalse($request->claimForExecution($second->workspaceId));

        $this->assertSame($first->workspaceId, $request->refresh()->workspace_id);

        // The loser, delivered: it finds the request no longer qualified and
        // stops before anything external happens.
        app()->call([$second, 'handle']);

        $this->assertSame($first->workspaceId, $request->refresh()->workspace_id);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame([], $this->allocatedWorkspaces());
    }

    /**
     * A preparation whose request moved out from under it stops where it
     * stands. Nothing is overwritten, and what it created is preserved.
     */
    public function test_a_stale_preparation_cannot_overwrite_a_request_it_no_longer_owns(): void
    {
        $request = $this->qualifiedRequest();

        // Between the checkout and the write that records its commit, someone
        // else takes the request over.
        $this->workspaces->afterCheckout = function () use ($request): void {
            FactoryRequest::whereKey($request->id)->update([
                'status' => FactoryRequestStatus::Prepared->value,
                'workspace_prepared_at' => now(),
            ]);
        };

        $job = new ExecuteFactoryRequest($request->id);

        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable) {
            // The job reports itself failed, which outside a worker surfaces
            // as an exception. What matters is what it did not write.
        }

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNull($request->source_commit);
        $this->assertNull($request->execution_failure);

        // Nothing was provisioned on top of it, and the workspace is still there.
        $this->assertSame([], $this->workspaces->provisioned);
        $this->assertSame([$job->workspaceId], $this->allocatedWorkspaces());
    }

    /**
     * The other half of that: a successful preparation whose final write does
     * not apply. The environment is real, so it is reported rather than
     * released — deleting the only evidence of a successful preparation is the
     * one repair that must never happen.
     */
    public function test_a_failed_final_persistence_preserves_the_environment(): void
    {
        $request = $this->qualifiedRequest();

        $this->workspaces->afterProvision = function () use ($request): void {
            FactoryRequest::whereKey($request->id)->update(['workspace_id' => null]);
        };

        $job = new ExecuteFactoryRequest($request->id);

        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable) {
            //
        }

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Preparing, $request->status);
        $this->assertNull($request->workspace_prepared_at);
        $this->assertNull($request->workspace_environment);

        // Provisioned, and left exactly as it is.
        $this->assertSame([$job->workspaceId], $this->workspaces->provisioned);
        $this->assertDirectoryExists($this->executionWorkspaceRoot.'/'.$job->workspaceId);
    }

    /*
    |--------------------------------------------------------------------------
    | Repository availability
    |--------------------------------------------------------------------------
    */

    #[DataProvider('unavailableRepositories')]
    public function test_an_unavailable_repository_prevents_source_acquisition(
        array $attributes,
        string $type,
    ): void {
        $repository = Repository::factory()->enabled()->verified()->create();
        $request = $this->qualifiedRequest(['repository_id' => $repository->id]);

        $repository->applyAdministrativeChange($attributes);

        $this->failingJob($request);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertSame('repository-availability', $request->execution_failure['phase']);
        $this->assertSame($type, $request->execution_failure['type']);

        // Nothing was cloned, and the qualification decision is untouched.
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame([], $this->allocatedWorkspaces());
        $this->assertSame(QualificationStrategy::FixBug->value, $request->strategy);
        $this->assertTrue($request->qualification_result['accepted']);
    }

    public static function unavailableRepositories(): array
    {
        return [
            'disabled' => [['enabled' => false], 'repository_disabled'],
            'never verified' => [['verified_at' => null, 'verified_commit' => null], 'repository_not_verified'],
            'no credential' => [['access_token' => null], 'repository_has_no_credentials'],
        ];
    }

    public function test_a_historical_untargeted_request_never_becomes_executable(): void
    {
        $request = FactoryRequest::factory()->untargeted()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => [
                'accepted' => true,
                'strategy' => QualificationStrategy::FixBug->value,
                'reason' => 'Recorded before repository targeting became mandatory.',
            ],
        ]);

        $this->failingJob($request);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertSame('repository_not_registered', $request->execution_failure['type']);
        $this->assertSame([], $this->workspaces->checkouts);
        $this->assertSame([], $this->allocatedWorkspaces());
    }

    public function test_an_unusable_persisted_reference_prevents_source_acquisition(): void
    {
        $request = $this->qualifiedRequest();
        $request->forceFill(['target_ref' => '--upload-pack=evil'])->saveQuietly();

        $this->failingJob($request);

        $this->assertSame('repository_default_branch_unusable', $request->refresh()->execution_failure['type']);
        $this->assertSame([], $this->workspaces->checkouts);
    }

    /*
    |--------------------------------------------------------------------------
    | Operational failures
    |--------------------------------------------------------------------------
    */

    #[DataProvider('workspaceFailures')]
    public function test_it_records_a_guarded_operational_failure(
        string $half,
        string $constructor,
        array $arguments,
        ?string $phase,
        string $expectedPhase,
        string $expectedType,
    ): void {
        $request = $this->qualifiedRequest();

        $exception = WorkspaceException::{$constructor}(...$arguments);

        if ($phase !== null) {
            $exception->during($phase);
        }

        $this->workspaces->{$half} = $exception;

        $this->failingJob($request);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertSame($expectedPhase, $request->execution_failure['phase']);
        $this->assertSame($expectedType, $request->execution_failure['type']);
        $this->assertNotNull($request->execution_failure['failed_at']);

        // The accepted decision and the selected strategy survive every one of
        // these: the Factory could not get an environment, and that is not a
        // reinterpretation of the work.
        $this->assertSame(QualificationStrategy::FixBug->value, $request->strategy);
        $this->assertTrue($request->qualification_result['accepted']);
    }

    /**
     * One case per failure the milestone requires to be distinguishable. The
     * exceptions are the real ones, built by the Workspace Manager's own named
     * constructors and labelled with the phase it labels them with.
     */
    public static function workspaceFailures(): array
    {
        return [
            'workspace allocation' => [
                'checkoutFailure', 'allocationFailed', ['/srv/workspaces/01J'], null,
                'workspace-allocation', 'allocation_failed',
            ],
            'repository identity' => [
                'checkoutFailure', 'identityMismatch', ['acme/app', 1, 2], 'repository-access',
                'repository-access', 'identity_mismatch',
            ],
            'authentication' => [
                'checkoutFailure', 'authenticationFailed', ['acme/app'], 'source-acquisition',
                'source-acquisition', 'authentication_failed',
            ],
            'clone' => [
                'checkoutFailure', 'cloneFailed', ['acme/app'], 'source-acquisition',
                'source-acquisition', 'clone_failed',
            ],
            'reference resolution' => [
                'checkoutFailure', 'referenceNotFound', ['release/2.1'], 'source-acquisition',
                'source-acquisition', 'reference_not_found',
            ],
            'invalid reference' => [
                'checkoutFailure', 'invalidReference', ['..'], null,
                'reference-resolution', 'invalid_reference',
            ],
            'working branch' => [
                'checkoutFailure', 'branchCreationFailed', ['factory/01J'], 'source-acquisition',
                'source-acquisition', 'branch_creation_failed',
            ],
            'environment configuration' => [
                'provisionFailure', 'missingDevContainerDefinition', ['.devcontainer/devcontainer.json'], 'environment',
                'environment', 'missing_dev_container_definition',
            ],
            'container provisioning' => [
                'provisionFailure', 'buildFailed', [], 'environment',
                'environment', 'build_failed',
            ],
            'workspace readiness' => [
                'provisionFailure', 'readinessCheckFailed', ['git is not installed'], 'readiness',
                'readiness', 'readiness_check_failed',
            ],
            'source acquisition timeout' => [
                'checkoutFailure', 'timedOut', ['Cloning the repository', 600], 'source-acquisition',
                'source-acquisition', 'timed_out',
            ],
        ];
    }

    public function test_a_failure_preserves_the_workspace_and_its_diagnostics(): void
    {
        $request = $this->qualifiedRequest();

        $this->workspaces->provisionFailure = WorkspaceException::buildFailed()
            ->during('environment')
            ->withContainer(str_repeat('c', 64))
            ->withDiagnostics('/srv/workspaces/01J/diagnostics/provision.log');

        $this->failingJob($request);

        $failure = $request->refresh()->execution_failure;

        // Kept for an operator, and withheld from the status API by the
        // controller's whitelist.
        $this->assertSame(str_repeat('c', 64), $failure['container_id']);
        $this->assertSame('/srv/workspaces/01J/diagnostics/provision.log', $failure['diagnostics_path']);

        // The source checkout, the working branch and the commit all survive.
        $this->assertNotNull($request->source_commit);
        $this->assertDirectoryExists((string) $request->workspace_path);
    }

    /**
     * The Workspace Manager's allocation messages name a directory on the
     * Factory host. Those sentences are for a terminal, so the recorded
     * explanation is the Factory's own.
     */
    public function test_a_recorded_failure_never_names_a_host_path(): void
    {
        $request = $this->qualifiedRequest();

        $this->workspaces->checkoutFailure = WorkspaceException::workspaceExists('/srv/workspaces/01JSECRET');

        $this->failingJob($request);

        $failure = $request->refresh()->execution_failure;

        $this->assertStringNotContainsString('/srv/workspaces', $failure['message']);
        $this->assertStringNotContainsString('01JSECRET', $failure['message']);
        $this->assertSame('workspace_exists', $failure['type']);
    }

    /**
     * A failure callback that belongs to an exhausted duplicate, or arrives
     * after the request was prepared, must change nothing.
     */
    public function test_a_failure_callback_cannot_invalidate_another_preparation(): void
    {
        $request = $this->qualifiedRequest();

        $this->runJob($request);

        $prepared = $request->refresh()->getAttributes();

        // A duplicate delivery of the same work, whose own claim failed, now
        // exhausts its attempts.
        (new ExecuteFactoryRequest($request->id))->failed(new \RuntimeException('exhausted'));

        // And the very attempt that prepared it, called back by mistake.
        (new ExecuteFactoryRequest($request->id, (string) $request->workspace_id))
            ->failed(new \RuntimeException('exhausted'));

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->status);
        $this->assertNull($request->execution_failure);
        $this->assertSame($prepared, $request->getAttributes());
    }

    public function test_a_timeout_is_recorded_as_one_when_ownership_holds(): void
    {
        $request = $this->qualifiedRequest();

        $job = new ExecuteFactoryRequest($request->id);

        // The worker's alarm goes off during the checkout, in the process that
        // is doing it, and calls back on a fresh copy of the message.
        $this->workspaces->afterCheckout = fn () => unserialize(serialize($job))->failed(new TimeoutExceededException('timed out'));

        try {
            app()->call([$job, 'handle']);
        } catch (\Throwable) {
            // A real worker is killed at this point and writes nothing more.
        }

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertSame('execution-timeout', $request->execution_failure['phase']);
        $this->assertSame('execution_timeout', $request->execution_failure['type']);

        // Still accepted, still the same strategy.
        $this->assertTrue($request->qualification_result['accepted']);
    }

    /**
     * The same message delivered again while its first delivery is still
     * working, or after that worker died. It carries every identifier the
     * first one does, so they prove nothing.
     */
    public function test_a_redelivery_that_exhausts_its_attempts_changes_nothing(): void
    {
        $request = $this->qualifiedRequest();
        $job = new ExecuteFactoryRequest($request->id);
        $request->claimForExecution($job->workspaceId);
        $before = $request->getAttributes();

        foreach ([new MaxAttemptsExceededException('again'), new TimeoutExceededException('late'), null] as $exception) {
            unserialize(serialize($job))->failed($exception);
        }

        $this->assertSame($before, $request->refresh()->getAttributes());
    }

    /**
     * A worker killed abruptly leaves the request `preparing`. That is an
     * observable interrupted state, and nothing reclaims it: no scheduled
     * recovery, no abandoned-workspace scan, no expiring claim.
     */
    public function test_interrupted_preparation_is_not_automatically_reclaimed(): void
    {
        $request = $this->qualifiedRequest();

        $job = new ExecuteFactoryRequest($request->id);
        $request->claimForExecution($job->workspaceId);
        $request->recordWorkspaceLocation($job->workspaceId, Workspace::pathFor($job->workspaceId));

        // Hours pass, and the work is dispatched again.
        $this->travel(6)->hours();

        $this->runJob($request);
        $this->runJob($request);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Preparing, $request->status);
        $this->assertSame($job->workspaceId, $request->workspace_id);
        $this->assertNotNull($request->workspace_path);
        $this->assertSame([], $this->workspaces->checkouts);
    }

    /*
    |--------------------------------------------------------------------------
    | What it does not do
    |--------------------------------------------------------------------------
    */

    public function test_a_strategy_that_is_not_implemented_is_left_prepared_and_invokes_no_ai(): void
    {
        Queue::fake();
        RequestQualificationAgent::fake([]);

        $request = $this->qualifiedRequest();

        $before = $request->fresh()->getAttributes();

        app()->call([new ExecuteFactoryRequest($request->id), 'handle']);

        $request->refresh();

        RequestQualificationAgent::assertNeverPrompted();
        Queue::assertNothingPushed();
        $this->assertSame(1, FactoryRequest::count());

        // The original submission and the qualification decision are untouched.
        $this->assertSame($before['payload'], $request->getAttributes()['payload']);
        $this->assertSame($before['payload_hash'], $request->payload_hash);
        $this->assertSame($before['strategy'], $request->strategy);
        $this->assertSame($before['qualification_result'], $request->getAttributes()['qualification_result']);

        // The environment was prepared, and then nothing was done in it: no
        // development command ran, and nothing was released.
        $this->assertCount(1, $this->workspaces->provisioned);
        $this->assertSame([], $this->workspaces->executed);
        $this->assertSame([], $this->workspaces->released);
    }

    public function test_it_trusts_the_persisted_request_rather_than_its_own_payload(): void
    {
        $request = $this->qualifiedRequest(['target_ref' => 'release/2.1'], QualificationStrategy::RunTests);

        $job = new ExecuteFactoryRequest($request->id);

        // The message carries one request identifier and one internally
        // generated workspace identifier. There is no strategy, instruction,
        // context, credential or Git reference in it that a forged delivery
        // could substitute.
        foreach (['strategy', 'context', 'reference', 'ref', 'token', 'repository'] as $absent) {
            $this->assertFalse(property_exists($job, $absent));
        }

        $serialised = serialize($job);

        $this->assertStringNotContainsString(QualificationStrategy::RunTests->value, $serialised);
        $this->assertStringNotContainsString('release/2.1', $serialised);
        $this->assertStringNotContainsString((string) $request->repository_id, $serialised);

        app()->call([$job, 'handle']);

        $this->assertSame('release/2.1', $this->workspaces->checkouts[0]['reference']);
        $this->assertSame(QualificationStrategy::RunTests->value, $request->refresh()->strategy);
    }

    public function test_no_credential_reaches_the_request_or_its_workspace_record(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create([
            'name' => 'acme/private-application',
            'access_token' => 'github_pat_supersecretcredential',
        ]);

        $request = $this->qualifiedRequest(['repository_id' => $repository->id]);

        $this->runJob($request);

        $row = (array) DB::table('factory_requests')->where('id', $request->id)->first();
        $serialised = (string) json_encode($row);

        $this->assertStringNotContainsString('github_pat_supersecretcredential', $serialised);
        $this->assertStringNotContainsString('acme/private-application', $serialised);
        $this->assertStringNotContainsString((string) $repository->clone_url, $serialised);
    }

    /*
    |--------------------------------------------------------------------------
    | Queue and retry policy
    |--------------------------------------------------------------------------
    */

    public function test_it_is_dispatched_onto_the_execution_queue(): void
    {
        Queue::fake();

        ExecuteFactoryRequest::dispatch('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        Queue::assertPushedOn('execution', ExecuteFactoryRequest::class);
    }

    public function test_it_is_dispatched_onto_the_configured_queue(): void
    {
        Queue::fake();

        config(['factory.execution.queue' => 'somewhere-else']);

        ExecuteFactoryRequest::dispatch('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        Queue::assertPushedOn('somewhere-else', ExecuteFactoryRequest::class);
    }

    public function test_it_gets_one_attempt_and_no_automatic_retry(): void
    {
        $request = $this->qualifiedRequest();

        $this->workspaces->provisionFailure = WorkspaceException::buildFailed()->during('environment');

        ExecuteFactoryRequest::dispatch($request->id);

        $this->artisan('queue:work', [
            '--queue' => 'execution',
            '--stop-when-empty' => true,
            '--sleep' => 0,
        ]);

        $request->refresh();

        $this->assertSame(FactoryRequestStatus::Failed, $request->status);
        $this->assertSame('build_failed', $request->execution_failure['type']);

        // One attempt, recorded once, and nothing requeued.
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(1, $this->workspaces->provisioned);
    }

    public function test_it_is_independently_dispatchable_and_runs_on_a_worker(): void
    {
        $request = $this->qualifiedRequest();

        ExecuteFactoryRequest::dispatch($request->id);

        $this->assertSame(1, DB::table('jobs')->count());

        $this->artisan('queue:work', [
            '--queue' => 'execution',
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--tries' => 1,
        ]);

        $this->assertSame(FactoryRequestStatus::Prepared, $request->refresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** @param  array<string, mixed>  $attributes */
    private function qualifiedRequest(
        array $attributes = [],
        QualificationStrategy $strategy = QualificationStrategy::FixBug,
    ): FactoryRequest {
        return FactoryRequest::factory()->create($attributes + [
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

    /**
     * Run a delivery that is expected to report itself failed.
     *
     * Outside a worker, {@see Queueable::fail()} throws rather
     * than recording a failed job, so the exception is swallowed here: what
     * these tests assert is the guarded write the job made before failing.
     */
    private function failingJob(FactoryRequest $request): void
    {
        try {
            $this->runJob($request);
        } catch (\Throwable) {
            //
        }
    }
}
