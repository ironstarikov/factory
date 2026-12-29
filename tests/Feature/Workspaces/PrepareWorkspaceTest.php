<?php

namespace Tests\Feature\Workspaces;

use App\Models\Repository;
use App\Workspaces\DevContainers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesGitFixtures;
use Tests\TestCase;

/**
 * php artisan factory:workspace:prepare — the administrative smoke test for a
 * complete workspace.
 *
 * The command is a thin shell over the Workspace Manager, so what is asserted
 * here is the shell: that it goes through the same service onboarding and
 * execution will use, what an operator is told on success and on failure, what
 * the exit code is, and that neither case shows them a credential or enables
 * anything.
 *
 * The clone and the GitHub metadata call are faked; Git is real; the Dev
 * Container CLI and Docker are faked.
 */
class PrepareWorkspaceTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesGitFixtures, RefreshDatabase;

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
        ]);

        // A real repository declares its own development environment, so the
        // fixture commits one and the clone brings it along.
        $this->commitDevContainerDefinition($this->origin);

        $this->fakeGitHubAndClone($this->repository);

        // Real local Git still has to run, so stray processes are deliberately
        // not prevented here.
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
    | Success
    |--------------------------------------------------------------------------
    */

    public function test_it_reports_everything_an_operator_needs(): void
    {
        $this->assertSame(0, $this->prepare());

        foreach ([
            'Prepared [ironstarikov/factory]',
            'Repository',
            'Workspace',
            'Source commit',
            'Working branch',
            'Container',
            'Development user',
            'Host workspace',
            'Host checkout',
            'Container workspace',
            'Environment readiness',
            'verified',
        ] as $expected) {
            $this->assertStringContainsString($expected, $this->output);
        }
    }

    public function test_it_reports_the_workspace_the_commit_and_the_branch_that_are_on_disk(): void
    {
        $this->assertSame(0, $this->prepare());

        $workspace = (string) $this->allocatedWorkspace();
        $checkout = $this->workspaceRoot.'/'.$workspace.'/repository';

        $this->assertStringContainsString($workspace, $this->output);
        $this->assertStringContainsString($this->inCheckout($checkout, ['rev-parse', 'HEAD']), $this->output);
        $this->assertStringContainsString('factory/'.$workspace, $this->output);
        $this->assertStringContainsString(
            'factory/'.$workspace,
            $this->inCheckout($checkout, ['rev-parse', '--abbrev-ref', 'HEAD']),
        );
    }

    public function test_it_reports_the_identities_needed_to_find_and_release_the_environment(): void
    {
        $this->assertSame(0, $this->prepare());

        $workspace = (string) $this->allocatedWorkspace();

        $this->assertStringContainsString('factory:workspace:release '.$workspace, $this->output);
        $this->assertStringContainsString(DevContainers::WORKSPACE_LABEL.'='.$workspace, $this->output);
    }

    public function test_it_reports_the_host_and_container_workspace_paths_separately(): void
    {
        $this->assertSame(0, $this->prepare());

        $workspace = (string) $this->allocatedWorkspace();

        $this->assertStringContainsString($this->workspaceRoot.'/'.$workspace.'/repository', $this->output);
        $this->assertStringContainsString('/workspaces/repository', $this->output);
    }

    public function test_it_goes_through_the_same_services_execution_will_use(): void
    {
        $this->assertSame(0, $this->prepare());

        // One checkout and one provisioning, through the Workspace Manager:
        // the command contains no Git, Docker or Dev Container knowledge of
        // its own.
        Process::assertRan(fn ($process) => in_array('clone', (array) $process->command, true));
        Process::assertRan(fn ($process) => ($process->command[1] ?? null) === 'up');
    }

    public function test_the_environment_is_left_running_for_inspection(): void
    {
        $this->assertSame(0, $this->prepare());

        $this->assertStringContainsString('The environment is still running', $this->output);
        $this->assertSame([], $this->invocationsContaining("'rm'"));
        $this->assertSame([], $this->invocationsContaining("'stop'"));
    }

    public function test_an_explicit_reference_is_honoured(): void
    {
        // A branch of its own, with a development environment of its own: the
        // definition that is provisioned is the one at the requested commit.
        $this->inCheckout($this->origin, ['checkout', '-q', 'feature/widget']);
        $this->commitDevContainerDefinition($this->origin, '{"image": "debian:bookworm"}');
        $this->inCheckout($this->origin, ['checkout', '-q', 'main']);

        $this->assertSame(0, $this->prepare('feature/widget'));

        $this->assertStringContainsString('Prepared [ironstarikov/factory]', $this->output);
        $this->assertSame(
            '{"image": "debian:bookworm"}',
            file_get_contents(sprintf(
                '%s/%s/repository/.devcontainer/devcontainer.json',
                $this->workspaceRoot,
                $this->allocatedWorkspace(),
            )),
        );
    }

    public function test_it_never_displays_a_credential(): void
    {
        $this->prepare();

        $this->assertStringNotContainsString(self::TOKEN, $this->output);
        $this->assertStringNotContainsString('github_pat_', $this->output);
    }

    /*
    |--------------------------------------------------------------------------
    | Registered versus enabled
    |--------------------------------------------------------------------------
    */

    public function test_a_registered_but_disabled_repository_can_be_prepared(): void
    {
        $this->assertFalse($this->repository->enabled);

        $this->assertSame(0, $this->prepare());

        $this->assertStringContainsString('Prepared [ironstarikov/factory]', $this->output);
        $this->assertStringContainsString('registered but not enabled', $this->output);
    }

    public function test_a_successful_preparation_does_not_enable_the_repository(): void
    {
        $this->assertSame(0, $this->prepare());

        $this->assertFalse($this->repository->fresh()->enabled);
    }

    public function test_an_enabled_repository_is_not_warned_about(): void
    {
        $this->repository->update(['enabled' => true]);

        $this->assertSame(0, $this->prepare());

        $this->assertStringNotContainsString('registered but not enabled', $this->output);
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    public function test_an_unknown_repository_is_refused(): void
    {
        $this->artisan('factory:workspace:prepare', ['repository' => '01MAZPFKT4FEW8ZXVEYGJMPCSD'])
            ->expectsOutputToContain('No repository is registered')
            ->assertFailed();
    }

    public function test_a_repository_without_a_dev_container_definition_fails_with_an_explanation(): void
    {
        $this->removeDevContainerDefinition($this->origin);

        $this->assertSame(1, $this->prepare());

        $this->assertStringContainsString('Could not prepare [ironstarikov/factory]', $this->output);
        $this->assertStringContainsString('.devcontainer/devcontainer.json', $this->output);
    }

    public function test_a_failed_preparation_reports_where_the_remains_are(): void
    {
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->prepare());

        $this->assertStringContainsString('did not pass readiness verification', $this->output);
        $this->assertStringContainsString('Host workspace', $this->output);
        $this->assertStringContainsString('Container', $this->output);
        $this->assertStringContainsString('kept as it is, for inspection', $this->output);
        $this->assertStringContainsString('Nothing was rebuilt, retried, repaired or removed', $this->output);
    }

    public function test_a_failed_preparation_keeps_the_checkout_it_acquired(): void
    {
        $this->answers['writable'] = false;

        $this->assertSame(1, $this->prepare());

        $workspace = $this->allocatedWorkspace();

        $this->assertDirectoryExists($this->workspaceRoot.'/'.$workspace.'/repository/.git');
        $this->assertFileExists($this->workspaceRoot.'/'.$workspace.'/repository/.devcontainer/devcontainer.json');
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** What the command printed, for the assertions that read values it generated. */
    private string $output = '';

    private function prepare(?string $reference = null): int
    {
        $exitCode = Artisan::call('factory:workspace:prepare', array_filter([
            'repository' => $this->repository->id,
            '--ref' => $reference,
        ], fn ($value) => $value !== null));

        $this->output = Artisan::output();

        return $exitCode;
    }

    /** The ULID of the workspace the command allocated. */
    private function allocatedWorkspace(): ?string
    {
        $entries = array_values(array_diff(scandir($this->workspaceRoot) ?: [], ['.', '..']));

        return $entries === [] ? null : $entries[0];
    }
}
