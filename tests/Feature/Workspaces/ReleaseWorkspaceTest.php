<?php

namespace Tests\Feature\Workspaces;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\TestCase;

/**
 * php artisan factory:workspace:release — the administrative counterpart.
 *
 * It exists to be run in a different process from the one that provisioned the
 * environment, which is the whole reason it takes a workspace identifier and
 * nothing else. What is asserted here is the shell: what an operator is told,
 * what the exit code is, and that it never touches the source.
 */
class ReleaseWorkspaceTest extends TestCase
{
    use PreparesDevContainerFixtures;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);
        $this->fakeDevContainerTooling($this->workspace);

        $this->prepared = $this->app->make(WorkspaceManager::class)->provision($this->workspace);
        $this->invocations = [];
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();

        parent::tearDown();
    }

    public function test_it_releases_the_environment_a_separate_invocation_provisioned(): void
    {
        $this->assertSame(0, $this->release($this->workspace->id));

        $this->assertStringContainsString('Released the environment of workspace', $this->output);
        $this->assertStringContainsString($this->prepared->shortContainerId(), $this->output);
        $this->assertStringContainsString('Containers removed', $this->output);
    }

    public function test_it_says_what_it_did_not_touch(): void
    {
        $this->release($this->workspace->id);

        $this->assertStringContainsString('working branch', $this->output);
        $this->assertStringContainsString('untouched', $this->output);
        $this->assertStringContainsString('workspace directory was not deleted', $this->output);

        $this->assertDirectoryExists($this->workspace->path);
        $this->assertDirectoryExists($this->workspace->repositoryPath.'/.git');
    }

    public function test_releasing_twice_is_safe_and_says_so(): void
    {
        $this->assertSame(0, $this->release($this->workspace->id));

        unset($this->containers[$this->prepared->containerId]);

        $this->assertSame(0, $this->release($this->workspace->id));
        $this->assertStringContainsString('No development environment belongs to workspace', $this->output);
        $this->assertStringContainsString('nothing was removed', $this->output);
    }

    public function test_it_reports_what_it_preserved_for_manual_cleanup(): void
    {
        $this->containers[$this->prepared->containerId]['Mounts'][] = [
            'Type' => 'volume',
            'Name' => 'dfp-node-modules-abc123',
            'Destination' => '/workspaces/repository/node_modules',
        ];

        $this->assertSame(0, $this->release($this->workspace->id));

        $this->assertStringContainsString('preserved for manual cleanup', $this->output);
        $this->assertStringContainsString('dfp-node-modules-abc123', $this->output);
        $this->assertStringContainsString('by its exact identifier', $this->output);
    }

    public function test_an_unknown_workspace_fails_with_an_explanation(): void
    {
        $this->assertSame(1, $this->release('01MAZS6N2DV7AYRV7DTE7RMKFW'));

        $this->assertStringContainsString('No workspace', $this->output);
        $this->assertStringContainsString('host paths and container identifiers are not accepted', $this->output);
    }

    public function test_a_host_path_is_refused(): void
    {
        $this->assertSame(1, $this->release($this->workspace->repositoryPath));

        $this->assertSame([], $this->invocationsContaining("'rm'"));
    }

    public function test_a_release_that_fails_exits_non_zero_and_explains(): void
    {
        $this->answers['docker'] = fn (array $arguments) => ($arguments[1] ?? '') === 'rm'
            ? Process::result(output: '', errorOutput: 'Error response from daemon', exitCode: 1)
            : null;

        $this->assertSame(1, $this->release($this->workspace->id));

        $this->assertStringContainsString('Could not release', $this->output);
        $this->assertStringContainsString('could not be removed', $this->output);
        $this->assertDirectoryExists($this->workspace->repositoryPath.'/.git');
    }

    private string $output = '';

    private function release(string $workspace): int
    {
        $exitCode = Artisan::call('factory:workspace:release', ['workspace' => $workspace]);

        $this->output = Artisan::output();

        return $exitCode;
    }
}
