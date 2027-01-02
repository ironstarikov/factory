<?php

namespace Tests\Feature\Workspaces;

use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\TestCase;

/**
 * Releasing the container resources of one workspace's environment.
 *
 * Release is addressed by workspace identifier and proves ownership from
 * labels, because the invocation that releases an environment is almost never
 * the one that provisioned it and there is no workspace table in between. What
 * cannot be proven is preserved and reported rather than removed, and the
 * source checkout survives all of it.
 */
class DevContainerReleaseTest extends TestCase
{
    use PreparesDevContainerFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);
        $this->fakeDevContainerTooling($this->workspace);

        $this->prepared = $this->manager()->provision($this->workspace);
        $this->invocations = [];
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | A targeted release
    |--------------------------------------------------------------------------
    */

    public function test_it_stops_and_removes_only_this_workspaces_container(): void
    {
        $release = $this->manager()->release($this->workspace->id);

        $this->assertSame($this->workspace->id, $release->workspaceId);
        $this->assertSame([$this->prepared->containerId], $release->containers);

        $this->assertSame(
            ['docker', 'stop', '--time', '10', $this->prepared->containerId],
            $this->invocationContaining("'stop'")['arguments'],
        );
        $this->assertSame(
            ['docker', 'rm', '--volumes', $this->prepared->containerId],
            $this->invocationContaining("'rm'")['arguments'],
        );
    }

    public function test_it_finds_the_environment_by_this_workspaces_identity_label(): void
    {
        $this->manager()->release($this->workspace->id);

        $arguments = $this->invocationContaining("'ps'")['arguments'];

        $this->assertContains('label='.DevContainers::WORKSPACE_LABEL.'='.$this->workspace->id, $arguments);
        $this->assertContains('--all', $arguments);
    }

    public function test_a_prepared_workspace_releases_the_same_environment_as_its_identifier(): void
    {
        $this->assertSame(
            [$this->prepared->containerId],
            $this->manager()->release($this->prepared)->containers,
        );
    }

    public function test_global_docker_cleanup_is_never_run(): void
    {
        $this->manager()->release($this->workspace->id);

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString("'prune'", $invocation['command']);
            $this->assertStringNotContainsString("'system'", $invocation['command']);
            $this->assertStringNotContainsString("'--all' '--force'", $invocation['command']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership
    |--------------------------------------------------------------------------
    */

    public function test_a_container_whose_labels_do_not_prove_ownership_is_preserved_and_reported(): void
    {
        // A container that answers the label filter but, on inspection, was
        // created from a different checkout.
        $this->containers[$this->prepared->containerId]['Config']['Labels'][DevContainers::FOLDER_LABEL]
            = '/var/lib/factory/workspaces/SOMEONE-ELSE/repository';

        $release = $this->manager()->release($this->workspace->id);

        $this->assertSame([], $release->containers);
        $this->assertStringContainsString('do not prove it belongs to this workspace', $release->retained[0]);
        $this->assertSame([], $this->invocationsContaining("'rm'"));
    }

    public function test_a_named_volume_is_preserved_and_reported_rather_than_removed(): void
    {
        $this->mountVolume($this->prepared->containerId, 'dfp-node-modules-abc123', anonymous: false);

        $release = $this->manager()->release($this->workspace->id);

        $this->assertSame([], $release->volumes);
        $this->assertTrue($this->volumeExists('dfp-node-modules-abc123'));
        $this->assertNotEmpty(array_filter(
            $release->retained,
            fn (string $r) => str_contains($r, 'dfp-node-modules-abc123'),
        ));

        // Looked up, never removed: a named volume is never deleted on the
        // strength of its name or of a name prefix.
        $this->assertNotEmpty($this->invocationsContaining("'volume' 'inspect'"));
        $this->assertSame([], $this->invocationsContaining("'volume' 'rm'"));
    }

    public function test_a_retained_volume_is_not_described_as_something_still_running(): void
    {
        $this->mountVolume($this->prepared->containerId, 'dfp-node-modules-abc123', anonymous: false);

        $release = $this->manager()->release($this->workspace->id);

        $reported = implode(' ', $release->retained);

        $this->assertStringContainsString('no longer in use by this workspace', $reported);
        $this->assertStringNotContainsString('running', $reported);
        $this->assertStringNotContainsString('may still be in use', $reported);
    }

    public function test_an_anonymous_volume_goes_with_its_container_and_is_reported_as_removed(): void
    {
        $this->mountVolume($this->prepared->containerId, str_repeat('a', 64));

        $release = $this->manager()->release($this->workspace->id);

        // "docker rm --volumes" removes a container's anonymous volumes, which
        // exist for one container and can belong to nothing else.
        $this->assertContains('--volumes', $this->invocationContaining("'rm'")['arguments']);
        $this->assertSame([str_repeat('a', 64)], $release->volumes);
        $this->assertSame([], $release->retained);
        $this->assertFalse($this->volumeExists(str_repeat('a', 64)));
    }

    public function test_releasing_one_environment_leaves_another_environments_dependency_volume_alone(): void
    {
        $other = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($other);
        $this->fakeDevContainerTooling($other);
        $otherPrepared = $this->manager()->provision($other);

        // Re-aimed at the first workspace, which is the one being released.
        $this->fakeDevContainerTooling($this->workspace);

        $this->mountVolume($this->prepared->containerId, str_repeat('a', 64));
        $this->mountVolume($otherPrepared->containerId, str_repeat('b', 64));

        $this->manager()->release($this->workspace->id);

        $this->assertFalse($this->volumeExists(str_repeat('a', 64)));
        $this->assertTrue($this->volumeExists(str_repeat('b', 64)));
    }

    /*
    |--------------------------------------------------------------------------
    | Isolation between workspaces
    |--------------------------------------------------------------------------
    */

    public function test_releasing_one_environment_does_not_affect_another(): void
    {
        $other = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($other);
        $this->fakeDevContainerTooling($other);
        $second = $this->manager()->provision($other);

        $this->invocations = [];

        $release = $this->manager()->release($this->workspace->id);

        $this->assertSame([$this->prepared->containerId], $release->containers);
        $this->assertNotContains($second->containerId, $release->containers);

        foreach ($this->invocationsContaining("'rm'") as $invocation) {
            $this->assertNotContains($second->containerId, $invocation['arguments']);
        }

        // The other workspace's checkout and environment are untouched.
        $this->assertDirectoryExists($other->repositoryPath.'/.git');
        $this->assertArrayHasKey($second->containerId, $this->containers);
    }

    /*
    |--------------------------------------------------------------------------
    | Docker Compose environments
    |--------------------------------------------------------------------------
    |
    | A Compose-based definition has supporting services, a project network and
    | possibly project volumes beyond the container the Dev Container CLI
    | attaches to. The project name is the Factory's own — it contains the
    | workspace ULID — so a resource carrying that exact project label belongs
    | to this workspace and to no other.
    |
    */

    public function test_a_compose_environments_services_networks_and_volumes_are_released_together(): void
    {
        $project = $this->prepared->composeProject;

        $this->containers[$this->prepared->containerId]['Config']['Labels']['com.docker.compose.project'] = $project;
        $this->containers['beef'.str_repeat('0', 60)] = [
            'Id' => 'beef'.str_repeat('0', 60),
            'State' => ['Running' => true],
            'Config' => ['Labels' => ['com.docker.compose.project' => $project, 'com.docker.compose.service' => 'database']],
            'HostConfig' => [],
            'Mounts' => [],
        ];

        $this->answers['docker'] = fn (array $arguments) => match (implode(' ', array_slice($arguments, 1, 3))) {
            'network ls --quiet' => Process::result($project.'_default'),
            'volume ls --quiet' => Process::result($project.'_database-data'),
            default => null,
        };

        $release = $this->manager()->release($this->workspace->id);

        $this->assertContains($this->prepared->containerId, $release->containers);
        $this->assertContains('beef'.str_repeat('0', 60), $release->containers);
        $this->assertSame([$project.'_default'], $release->networks);
        $this->assertSame([$project.'_database-data'], $release->volumes);
    }

    public function test_compose_resources_are_found_by_this_workspaces_exact_project_and_not_by_a_prefix(): void
    {
        $project = $this->prepared->composeProject;

        $this->containers[$this->prepared->containerId]['Config']['Labels']['com.docker.compose.project'] = $project;

        $this->answers['docker'] = fn (array $arguments) => in_array($arguments[1] ?? '', ['network', 'volume'], true)
            ? Process::result('')
            : null;

        $this->manager()->release($this->workspace->id);

        foreach ($this->invocationsContaining("'ls'") as $invocation) {
            $this->assertContains('label=com.docker.compose.project='.$project, $invocation['arguments']);
            $this->assertNotContains('--filter', array_filter(
                $invocation['arguments'],
                fn (string $a) => str_starts_with($a, 'name='),
            ));
        }
    }

    public function test_a_compose_project_that_is_not_this_workspaces_is_left_entirely_alone(): void
    {
        $this->containers[$this->prepared->containerId]['Config']['Labels']['com.docker.compose.project'] = 'someone-elses-stack';

        $release = $this->manager()->release($this->workspace->id);

        // The labelled container is still ours, so it goes; nothing else in a
        // project the Factory did not name is touched.
        $this->assertSame([$this->prepared->containerId], $release->containers);
        $this->assertSame([], $release->networks);
        $this->assertSame([], $release->volumes);
        $this->assertNotEmpty(array_filter(
            $release->retained,
            fn (string $r) => str_contains($r, 'someone-elses-stack'),
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Repetition and absence
    |--------------------------------------------------------------------------
    */

    public function test_releasing_the_same_workspace_twice_is_safe(): void
    {
        $first = $this->manager()->release($this->workspace->id);

        // The fake container registry is what the second release now sees.
        unset($this->containers[$this->prepared->containerId]);

        $second = $this->manager()->release($this->workspace->id);

        $this->assertSame([$this->prepared->containerId], $first->containers);
        $this->assertSame([], $second->containers);
        $this->assertSame([], $second->retained);
        $this->assertFalse($second->removedAnything());
    }

    public function test_releasing_a_workspace_that_never_had_an_environment_removes_nothing(): void
    {
        $other = $this->prepareWorkspaceFixture();

        $this->assertFalse($this->manager()->release($other->id)->removedAnything());
    }

    public function test_an_unknown_workspace_is_refused(): void
    {
        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Release is addressed by workspace identifier only');

        $this->manager()->release('01MAZS6N2DV7AYRV7DTE7RMKFW');
    }

    public function test_a_host_path_is_not_accepted_in_place_of_a_workspace_identifier(): void
    {
        foreach ([$this->workspace->path, $this->workspace->repositoryPath, '../../etc', $this->prepared->containerId] as $substitute) {
            try {
                $this->manager()->release($substitute);
                $this->fail('A workspace identifier was expected to be required.');
            } catch (WorkspaceException $e) {
                $this->assertStringContainsString('host paths and container identifiers are not accepted', $e->getMessage());
            }
        }

        $this->assertSame([], $this->invocationsContaining("'rm'"));
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    public function test_a_container_that_cannot_be_removed_is_reported_as_a_release_failure(): void
    {
        $this->answers['docker'] = fn (array $arguments) => ($arguments[1] ?? '') === 'rm'
            ? Process::result(output: '', errorOutput: 'Error response from daemon: cannot remove container', exitCode: 1)
            : null;

        try {
            $this->manager()->release($this->workspace->id);
            $this->fail('The release was expected to fail.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('could not be released', $e->getMessage());
            $this->assertStringContainsString('could not be removed', $e->getMessage());
            $this->assertStringContainsString('untouched', $e->getMessage());
            $this->assertSame($this->workspace->id, $e->workspaceId);
            $this->assertSame($this->workspace->repositoryPath, $e->repositoryPath);
        }
    }

    public function test_an_unreachable_docker_daemon_is_reported_as_one(): void
    {
        $this->answers['docker'] = fn () => Process::result(
            output: '',
            errorOutput: 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock.',
            exitCode: 1,
        );

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Docker daemon is not reachable');

        $this->manager()->release($this->workspace->id);
    }

    public function test_a_failed_release_never_deletes_anything_in_the_checkout(): void
    {
        $this->answers['docker'] = fn (array $arguments) => ($arguments[1] ?? '') === 'rm'
            ? Process::result(output: '', errorOutput: 'cannot remove', exitCode: 1)
            : null;

        try {
            $this->manager()->release($this->workspace->id);
        } catch (WorkspaceException) {
            // Asserted below.
        }

        $this->assertDirectoryExists($this->workspace->repositoryPath.'/.git');
        $this->assertFileExists($this->workspace->repositoryPath.'/.devcontainer/devcontainer.json');
    }

    /*
    |--------------------------------------------------------------------------
    | What release never touches
    |--------------------------------------------------------------------------
    */

    public function test_the_source_checkout_its_branch_and_its_generated_files_all_survive(): void
    {
        file_put_contents($this->workspace->repositoryPath.'/generated-by-preparation.txt', 'kept');
        file_put_contents($this->workspace->repositoryPath.'/source.txt', 'edited in the container');

        $this->manager()->release($this->workspace->id);

        $this->assertDirectoryExists($this->workspace->path);
        $this->assertDirectoryExists($this->workspace->repositoryPath.'/.git');
        $this->assertSame('kept', file_get_contents($this->workspace->repositoryPath.'/generated-by-preparation.txt'));
        $this->assertSame('edited in the container', file_get_contents($this->workspace->repositoryPath.'/source.txt'));

        exec('git -C '.escapeshellarg($this->workspace->repositoryPath).' rev-parse --abbrev-ref HEAD', $output);
        $this->assertSame($this->workspace->branch, trim($output[0]));
    }

    public function test_release_never_deletes_the_workspace_directory(): void
    {
        $this->manager()->release($this->workspace->id);

        $this->assertDirectoryExists($this->workspace->path);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function manager(): WorkspaceManager
    {
        return $this->app->make(WorkspaceManager::class);
    }
}
