<?php

namespace Tests\Feature\Repositories;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesGitFixtures;
use Tests\Concerns\PreparesRemoteBranchFixtures;
use Tests\TestCase;

/**
 * php artisan factory:repository:verify — repository onboarding, end to end.
 *
 * Verification is the one operation that performs every external thing the
 * Factory needs from a repository, so these tests exercise it through the
 * command rather than the service: what is interesting is the whole sequence,
 * what is recorded at the end of it, and what an administrator is told.
 *
 * What is real here: the workspace root, the clone, the checkout, the working
 * branch, every local Git operation, and — through the fixture remote — the
 * push, the ref leases and the branch deletion. What is faked: the GitHub
 * metadata and pull request calls, the authenticated clone, the Dev Container
 * CLI and Docker. Nothing needs the network, a GitHub credential or Docker.
 *
 * The Workspace Manager's own behaviour is covered by its tests and is not
 * re-asserted here.
 */
class VerifyRepositoryTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesGitFixtures, PreparesRemoteBranchFixtures, RefreshDatabase;

    private const TOKEN = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789';

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->prepareGitFixtures();

        $this->repository = Repository::factory()->create([
            'github_id' => 987654321,
            'name' => 'ironstarikov/factory',
            'clone_url' => 'https://github.com/ironstarikov/factory.git',
            'default_branch' => 'main',
            'access_token' => self::TOKEN,
            'enabled' => false,
        ]);

        // A repository the Factory can work on declares its own development
        // environment, and the clone brings it along.
        $this->commitDevContainerDefinition($this->origin);

        // Registered first: the pull request read is a "gh api" call too, and
        // the metadata handler would otherwise answer it.
        $this->fakeRemoteOperations();
        $this->fakeGitHubAndClone($this->repository);
        $this->fakeDevContainerTooling(preventStrayProcesses: false);
    }

    protected function tearDown(): void
    {
        $this->discardGitFixtures();
        $this->discardDevContainerFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | A disabled repository passing verification
    |--------------------------------------------------------------------------
    */

    public function test_a_registered_but_disabled_repository_can_be_verified(): void
    {
        $this->assertFalse($this->repository->enabled);

        $this->assertSame(0, $this->verify());

        $this->assertStringContainsString('Verified [ironstarikov/factory]', $this->output);
    }

    public function test_every_stage_is_reported(): void
    {
        $this->assertSame(0, $this->verify());

        foreach ([
            'Source acquisition',
            'Remote branch publishing',
            'Remote branch cleanup',
            'Pull request access',
            'Development environment provisioning',
            'Workspace readiness',
            'Local resource cleanup',
            'passed',
            'Repository state',
        ] as $expected) {
            $this->assertStringContainsString($expected, $this->output);
        }
    }

    public function test_the_verified_commit_and_timestamp_are_recorded(): void
    {
        $this->assertSame(0, $this->verify());

        $repository = $this->repository->fresh();

        $this->assertSame($this->sourceCommit(), $repository->verified_commit);
        $this->assertNotNull($repository->verified_at);
        $this->assertStringContainsString($this->sourceCommit(), $this->output);
        $this->assertStringContainsString($repository->verified_at->toDateTimeString(), $this->output);
    }

    public function test_an_empty_pull_request_collection_is_a_successful_result(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertStringContainsString('pull requests are readable (0 on the first page', $this->output);
    }

    public function test_the_disclosure_about_the_temporary_remote_branch_is_made(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertStringContainsString('creates a temporary branch', $this->output);
        $this->assertStringContainsString('may react', $this->output);
    }

    public function test_verified_write_access_is_not_claimed_for_pull_requests(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertStringContainsString('Read access to pull requests was verified', $this->output);
        $this->assertStringContainsString('cannot be inferred from the branch push', $this->output);
    }

    public function test_it_never_displays_a_credential(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertStringNotContainsString(self::TOKEN, $this->output);
        $this->assertStringNotContainsString('github_pat_', $this->output);
    }

    /*
    |--------------------------------------------------------------------------
    | Enabling
    |--------------------------------------------------------------------------
    */

    public function test_without_the_flag_the_enabled_state_is_preserved(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertFalse($this->repository->fresh()->enabled);
        $this->assertStringContainsString('disabled', $this->output);
        $this->assertStringContainsString('--enable', $this->output);
    }

    public function test_an_already_enabled_repository_stays_enabled_without_the_flag(): void
    {
        $this->repository->update(['enabled' => true]);

        $this->assertSame(0, $this->verify());

        $this->assertTrue($this->repository->fresh()->enabled);
    }

    public function test_the_flag_enables_the_repository_after_a_successful_verification(): void
    {
        $this->assertSame(0, $this->verify(enable: true));

        $repository = $this->repository->fresh();

        $this->assertTrue($repository->enabled);
        $this->assertSame($this->sourceCommit(), $repository->verified_commit);
        $this->assertStringContainsString('enabled', $this->output);
    }

    public function test_a_failed_verification_never_enables_a_repository(): void
    {
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->verify(enable: true));

        $this->assertFalse($this->repository->fresh()->enabled);
    }

    public function test_a_previously_verified_repository_is_not_enabled_on_that_history_alone(): void
    {
        $this->repository->update(['verified_at' => '2026-12-01 09:00:00', 'verified_commit' => $this->commits['first']]);
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->verify(enable: true));

        $this->assertFalse($this->repository->fresh()->enabled);
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing the temporary branch
    |--------------------------------------------------------------------------
    */

    public function test_the_push_is_an_explicit_conditional_creation_of_the_factory_branch(): void
    {
        $this->assertSame(0, $this->verify());

        $branch = $this->publishedBranch();
        $ref = 'refs/heads/'.$branch;

        $push = $this->remoteInvocationsContaining("'push'")[0];

        $this->assertContains('--atomic', $push['arguments']);
        $this->assertContains('--no-verify', $push['arguments']);
        // An empty expected value: Git requires the remote ref to be absent.
        $this->assertContains('--force-with-lease='.$ref.':', $push['arguments']);
        // A fully qualified refspec, and exactly one.
        $this->assertContains($ref.':'.$ref, $push['arguments']);
        $this->assertNotContains('--force', $push['arguments']);
        $this->assertNotContains('--mirror', $push['arguments']);
        $this->assertNotContains('--all', $push['arguments']);
        $this->assertNotContains('--tags', $push['arguments']);
    }

    public function test_the_branch_really_reaches_the_remote_and_is_then_deleted(): void
    {
        $before = $this->remoteBranches();

        $this->assertSame(0, $this->verify());

        $branch = $this->publishedBranch();

        // It was created at the verified commit…
        $this->assertNotEmpty($this->remoteInvocationsContaining("'push'"));
        // …and it is gone again.
        $this->assertNull($this->remoteBranch($branch));
        $this->assertSame($before, $this->remoteBranches());
    }

    public function test_only_the_factory_branch_is_ever_pushed(): void
    {
        $this->assertSame(0, $this->verify());

        $branch = $this->publishedBranch();

        foreach ($this->remoteInvocationsContaining("'push'") as $push) {
            foreach ($push['arguments'] as $argument) {
                if (str_contains($argument, 'refs/heads/')) {
                    $this->assertStringContainsString($branch, $argument);
                    $this->assertStringNotContainsString('refs/heads/main', $argument);
                }
            }
        }
    }

    public function test_the_default_branch_on_the_remote_is_untouched(): void
    {
        $main = $this->remoteBranch('main');

        $this->assertSame(0, $this->verify());

        $this->assertSame($main, $this->remoteBranch('main'));
    }

    public function test_an_unrelated_remote_branch_is_never_deleted(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertNotNull($this->remoteBranch('feature/widget'));
        $this->assertNotNull($this->remoteBranch('agreed'));
    }

    public function test_the_deletion_is_conditional_on_the_published_commit(): void
    {
        $this->assertSame(0, $this->verify());

        $branch = $this->publishedBranch();
        $deletion = $this->remoteInvocationsContaining("':refs/heads/".$branch."'")[0];

        $this->assertContains(
            '--force-with-lease=refs/heads/'.$branch.':'.$this->sourceCommit(),
            $deletion['arguments'],
        );
        $this->assertContains(':refs/heads/'.$branch, $deletion['arguments']);
    }

    public function test_a_rejected_push_is_reported_as_a_publishing_failure(): void
    {
        $this->fakeRejectedPush('remote: Permission to ironstarikov/factory.git denied. fatal: unable to access');

        $this->assertSame(1, $this->verify());

        $this->assertStringContainsString('Remote branch publishing failed', $this->output);
        $this->assertStringContainsString('Contents: Read and write', $this->output);
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    public function test_an_ambiguous_push_outcome_reports_the_branch_and_the_expected_commit(): void
    {
        // The push fails *after* the remote accepted the ref: the Factory
        // cannot tell whether it published, so it says so and stops.
        Process::fake([
            self::GIT_PUSH_PATTERN => function ($process) {
                // The remote accepted the ref and the client then lost the
                // connection: exactly the case where a push's outcome cannot
                // be inferred from its exit code.
                $this->againstTheFixtureRemote($process);

                return Process::result(output: '', errorOutput: 'fatal: the remote end hung up unexpectedly', exitCode: 128);
            },
        ]);

        $this->assertSame(1, $this->verify());

        $branch = $this->publishedBranch();

        $this->assertStringContainsString('did not complete cleanly', $this->output);
        $this->assertStringContainsString($branch, $this->output);
        $this->assertStringContainsString($this->sourceCommit(), $this->output);
        $this->assertStringContainsString('Remote branch', $this->output);
        $this->assertStringContainsString('Expected commit', $this->output);

        // Reported, not cleaned up: the Factory does not retry an operation
        // whose outcome it could not establish.
        $this->assertSame($this->sourceCommit(), $this->remoteBranch($branch));
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    /*
    |--------------------------------------------------------------------------
    | Pull request access
    |--------------------------------------------------------------------------
    */

    public function test_a_credential_that_cannot_read_pull_requests_fails_verification(): void
    {
        $this->fakeUnreadablePullRequests();

        $this->assertSame(1, $this->verify());

        $this->assertStringContainsString('Pull request access failed', $this->output);
        $this->assertStringContainsString('Pull requests: Read', $this->output);
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    public function test_pull_requests_are_only_ever_read(): void
    {
        $this->assertSame(0, $this->verify());

        // Every "gh" call verification makes is a GET of a collection.
        Process::assertRan(fn ($process) => in_array('repos/ironstarikov/factory/pulls?state=all&per_page=1', (array) $process->command, true));
        Process::assertDidntRun(fn ($process) => in_array('--method', (array) $process->command, true));
    }

    /*
    |--------------------------------------------------------------------------
    | The development environment
    |--------------------------------------------------------------------------
    */

    public function test_a_repository_whose_environment_cannot_be_provisioned_fails(): void
    {
        $this->removeDevContainerDefinition($this->origin);

        $this->assertSame(1, $this->verify());

        $this->assertStringContainsString('Development environment provisioning failed', $this->output);
        $this->assertStringContainsString('.devcontainer/devcontainer.json', $this->output);
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    public function test_docker_not_answering_is_not_reported_as_the_repositorys_fault(): void
    {
        $this->answers['read-configuration'] = Process::result(output: '', errorOutput: '', exitCode: 1);
        $this->answers['docker'] = fn (array $arguments) => ($arguments[1] ?? null) === 'version'
            ? Process::result(output: '', errorOutput: 'Cannot connect to the Docker daemon.', exitCode: 1)
            : null;

        $this->assertSame(1, $this->verify());

        $this->assertStringContainsString('The Docker daemon is not reachable', $this->output);
        $this->assertStringNotContainsString('Dev Container definition could not be used', $this->output);
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    public function test_an_environment_that_fails_readiness_is_reported_as_a_readiness_failure(): void
    {
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->verify());

        $this->assertStringContainsString('Workspace readiness failed', $this->output);
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    public function test_the_factory_never_prepares_the_environment_itself(): void
    {
        $this->assertSame(0, $this->verify());

        // One "devcontainer up" against the repository's own definition, and
        // no package manager, language runtime or service command of ours.
        Process::assertRan(fn ($process) => ($process->command[1] ?? null) === 'up');

        foreach (['composer', 'npm', 'pip', 'bundle', 'make', 'apt-get'] as $tool) {
            Process::assertDidntRun(fn ($process) => ($process->command[0] ?? null) === $tool);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Cleanup
    |--------------------------------------------------------------------------
    */

    public function test_a_successful_verification_releases_and_removes_its_workspace(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertSame([], array_values(array_diff(scandir($this->workspaceRoot) ?: [], ['.', '..'])));
        $this->assertStringContainsString('the verification workspace was removed', $this->output);
    }

    public function test_cleanup_removes_only_this_workspace_and_never_prunes(): void
    {
        $neighbour = $this->workspaceRoot.'/01MAZPFKT4FEW8ZXVEYGJMPCSD';
        mkdir($neighbour.'/repository', 0o700, true);

        $this->assertSame(0, $this->verify());

        $this->assertDirectoryExists($neighbour.'/repository');

        foreach ($this->invocationsContaining("'docker'") as $invocation) {
            $this->assertNotContains('prune', $invocation['arguments']);
            $this->assertNotContains('system', $invocation['arguments']);
        }
    }

    public function test_a_retained_resource_prevents_the_verification_from_being_recorded(): void
    {
        // A named volume cannot be proven to belong to one workspace, so
        // release preserves it — which means verification has not cleaned up
        // after itself and must not be recorded.
        $this->rememberVolume('verification-cache');
        $this->answers['container'] = ['Mounts' => [1 => [
            'Type' => 'volume',
            'Name' => 'verification-cache',
            'Destination' => '/cache',
            'RW' => true,
        ]]];

        $this->assertSame(1, $this->verify());

        $this->assertStringContainsString('Local resource cleanup failed', $this->output);
        $this->assertStringContainsString('still present', $this->output);
        $this->assertNull($this->repository->fresh()->verified_at);
    }

    public function test_a_failed_verification_preserves_its_workspace_for_inspection(): void
    {
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->verify());

        $workspace = (string) $this->allocatedWorkspace();

        $this->assertDirectoryExists($this->workspaceRoot.'/'.$workspace.'/repository/.git');
        $this->assertStringContainsString('Workspace', $this->output);
        $this->assertStringContainsString($workspace, $this->output);
        $this->assertStringContainsString('kept for inspection', $this->output);
        $this->assertStringContainsString('factory:workspace:release '.$workspace, $this->output);
    }

    /*
    |--------------------------------------------------------------------------
    | What a failure must not do
    |--------------------------------------------------------------------------
    */

    public function test_a_failure_preserves_a_previous_successful_verification(): void
    {
        $this->repository->update([
            'verified_at' => '2026-12-01 09:00:00',
            'verified_commit' => $this->commits['first'],
        ]);

        $this->answers['writable'] = false;

        $this->assertSame(1, $this->verify());

        $repository = $this->repository->fresh();

        $this->assertSame($this->commits['first'], $repository->verified_commit);
        $this->assertSame('2026-12-01 09:00:00', $repository->verified_at->toDateTimeString());
        $this->assertStringContainsString('previous successful verification is unchanged', $this->output);
    }

    public function test_a_failure_never_disables_an_enabled_repository(): void
    {
        $this->repository->update(['enabled' => true]);
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->verify());

        $this->assertTrue($this->repository->fresh()->enabled);
        $this->assertStringContainsString('still enabled', $this->output);
    }

    /*
    |--------------------------------------------------------------------------
    | Consistency with the registration
    |--------------------------------------------------------------------------
    */

    public function test_a_credential_replaced_during_verification_is_not_recorded_against(): void
    {
        // The replacement lands while the development environment is coming
        // up, which is the longest window verification has.
        $this->whenTheEnvironmentComesUp(fn () => $this->replaceRegistration([
            'access_token' => 'github_pat_11REPLACEDMIDVERIFICATION0000000000000000',
        ]));

        $this->assertSame(1, $this->verify());

        $repository = $this->repository->fresh();

        $this->assertNull($repository->verified_at);
        $this->assertNull($repository->verified_commit);
        $this->assertStringContainsString('Verification persistence failed', $this->output);
        $this->assertStringContainsString('changed while it was being verified', $this->output);
    }

    public function test_metadata_changed_during_verification_is_not_recorded_against(): void
    {
        $this->whenTheEnvironmentComesUp(fn () => $this->replaceRegistration(['default_branch' => 'trunk']));

        $this->assertSame(1, $this->verify(enable: true));

        $repository = $this->repository->fresh();

        $this->assertNull($repository->verified_at);
        $this->assertFalse($repository->enabled);
    }

    public function test_an_administrative_disabling_during_verification_prevents_enabling(): void
    {
        $this->repository->update(['enabled' => true]);

        $this->whenTheEnvironmentComesUp(fn () => Artisan::call('factory:repository:disable', [
            'repository' => $this->repository->id,
        ]));

        $this->assertSame(1, $this->verify(enable: true));

        $repository = $this->repository->fresh();

        // The administrative decision made during the run is the most recent
        // one, and it stands.
        $this->assertFalse($repository->enabled);
        $this->assertNull($repository->verified_at);
    }

    public function test_disabling_an_already_disabled_repository_during_verification_still_prevents_enabling(): void
    {
        $this->assertFalse($this->repository->enabled);

        // The case a column comparison cannot see and a timestamp cannot
        // reliably distinguish: an explicit decision that changes no value.
        $this->whenTheEnvironmentComesUp(fn () => Artisan::call('factory:repository:disable', [
            'repository' => $this->repository->id,
        ]));

        $this->assertSame(1, $this->verify(enable: true));

        $repository = $this->repository->fresh();

        $this->assertFalse($repository->enabled);
        $this->assertNull($repository->verified_at);
        $this->assertNull($repository->verified_commit);
    }

    public function test_a_concurrent_verification_result_is_not_overwritten(): void
    {
        // Another verification of the same repository finishing while this one
        // is still provisioning.
        $this->whenTheEnvironmentComesUp(function () {
            Repository::query()->whereKey($this->repository->id)->first()->applyAdministrativeChange([
                'verified_at' => '2026-12-28 12:00:00',
                'verified_commit' => $this->commits['first'],
            ]);
        });

        $this->assertSame(1, $this->verify());

        $repository = $this->repository->fresh();

        $this->assertSame($this->commits['first'], $repository->verified_commit);
        $this->assertSame('2026-12-28 12:00:00', $repository->verified_at->toDateTimeString());
        $this->assertStringContainsString('Verification persistence failed', $this->output);
        $this->assertStringContainsString('changed while it was being verified', $this->output);
    }

    public function test_a_successful_verification_moves_the_registration_revision(): void
    {
        $before = (int) $this->repository->fresh()->revision;

        $this->assertSame(0, $this->verify());

        $this->assertSame($before + 1, (int) $this->repository->fresh()->revision);
    }

    /*
    |--------------------------------------------------------------------------
    | Authenticated operations and the repository's own code
    |--------------------------------------------------------------------------
    */

    public function test_no_authenticated_git_operation_runs_after_the_repositorys_own_code(): void
    {
        // The repository's lifecycle scripts run inside "devcontainer up", in
        // a container that can write to the checkout. Every credentialled Git
        // operation must already be finished by then, because the checkout's
        // remotes, hooks and configuration are no longer only ours.
        $afterProvisioning = null;

        $this->whenTheEnvironmentComesUp(function () use (&$afterProvisioning) {
            $afterProvisioning = count($this->remoteInvocations);
        });

        $this->assertSame(0, $this->verify());

        $this->assertNotNull($afterProvisioning, 'The environment never came up.');
        $this->assertGreaterThan(0, $afterProvisioning);
        $this->assertCount($afterProvisioning, $this->remoteInvocations);
    }

    public function test_every_authenticated_operation_addresses_the_registered_clone_url(): void
    {
        $this->assertSame(0, $this->verify());

        foreach ($this->remoteInvocations as $invocation) {
            $this->assertContains('https://github.com/ironstarikov/factory.git', $invocation['arguments']);
            $this->assertNotContains('origin', $invocation['arguments']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Credential isolation
    |--------------------------------------------------------------------------
    */

    public function test_the_credential_reaches_the_remote_operations_only_through_the_environment(): void
    {
        $this->assertSame(0, $this->verify());

        $this->assertNotEmpty($this->remoteInvocationsContaining("'push'"));

        foreach ($this->remoteInvocations as $invocation) {
            $this->assertSame(self::TOKEN, $invocation['environment']['GH_TOKEN'] ?? null);
            $this->assertStringNotContainsString(self::TOKEN, $invocation['command']);
        }
    }

    public function test_no_credential_reaches_the_development_environment(): void
    {
        $this->assertSame(0, $this->verify());

        foreach ($this->invocationsContaining("'devcontainer'") as $invocation) {
            $this->assertFalse($invocation['environment']['GH_TOKEN'] ?? false);
            $this->assertStringNotContainsString(self::TOKEN, $invocation['command']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The command itself
    |--------------------------------------------------------------------------
    */

    public function test_an_unknown_repository_is_refused(): void
    {
        $this->artisan('factory:repository:verify', ['repository' => '01MAZPFKT4FEW8ZXVEYGJMPCSD'])
            ->expectsOutputToContain('No repository is registered')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private const GIT_PUSH_PATTERN = "*'push'*";

    /**
     * Run something the first time the fake Docker CLI is consulted.
     *
     * Which is during provisioning: the longest-running stage, and therefore
     * the realistic window for an administrator to change a registration under
     * a verification that is already in flight.
     */
    private function whenTheEnvironmentComesUp(callable $change): void
    {
        $done = false;

        $this->answers['docker'] = function () use ($change, &$done) {
            if (! $done) {
                $done = true;
                $change();
            }

            // Null: the fake answers this invocation as it normally would.
            return null;
        };
    }

    /** Change the registration the way an administrative command would. */
    private function replaceRegistration(array $attributes): void
    {
        $repository = Repository::query()->whereKey($this->repository->id)->first();

        $repository->forceFill($attributes);
        // Explicitly, so the change is detectable even within the same second.
        $repository->updated_at = now()->addMinute();
        $repository->save();
    }

    /** What the command printed. */
    private string $output = '';

    private function verify(bool $enable = false): int
    {
        $exitCode = Artisan::call('factory:repository:verify', array_filter([
            'repository' => $this->repository->id,
            '--enable' => $enable ?: null,
        ], fn ($value) => $value !== null));

        $this->output = Artisan::output();

        return $exitCode;
    }

    /**
     * The commit the registered default branch is actually at.
     *
     * The fixture commits a development environment onto "main" after it
     * records its own commits, so the tip is read back rather than assumed.
     */
    private function sourceCommit(): string
    {
        return $this->inCheckout($this->origin, ['rev-parse', 'main']);
    }

    /**
     * The branch verification published, read off the push it constructed.
     *
     * A successful verification removes its workspace, so the directory is not
     * there afterwards to take the name from.
     */
    private function publishedBranch(): string
    {
        foreach ($this->remoteInvocations as $invocation) {
            foreach ($invocation['arguments'] as $argument) {
                if (preg_match('#(factory/[0-9A-HJKMNP-TV-Z]{26})#', $argument, $matches) === 1) {
                    return $matches[1];
                }
            }
        }

        $this->fail('No remote operation named a Factory working branch.');
    }

    /** The ULID of the workspace verification allocated, failed or not. */
    private function allocatedWorkspace(): ?string
    {
        foreach (array_diff(scandir($this->workspaceRoot) ?: [], ['.', '..']) as $entry) {
            if ($entry !== '01MAZPFKT4FEW8ZXVEYGJMPCSD') {
                return $entry;
            }
        }

        return null;
    }
}
