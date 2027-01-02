<?php

namespace Tests\Unit\Workspaces;

use App\Workspaces\CommandResult;
use App\Workspaces\DevContainers;
use App\Workspaces\EnvironmentRelease;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The objects a prepared environment is described with.
 *
 * All three are plain, readonly and deliberately small. What is asserted here
 * is what they are allowed to contain — because these are the values that
 * travel into reports, and one day into logs and queue payloads.
 */
class PreparedWorkspaceTest extends TestCase
{
    private const WORKSPACE = '01JF8Z4K3M7Q0X9V2T6B5N1C4D';

    private const CONTAINER = '1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b';

    /*
    |--------------------------------------------------------------------------
    | PreparedWorkspace
    |--------------------------------------------------------------------------
    */

    public function test_it_identifies_the_workspace_the_container_and_the_workspace_inside_it(): void
    {
        $prepared = $this->prepared();

        $this->assertSame(self::WORKSPACE, $prepared->workspaceId());
        $this->assertSame('/srv/factory/workspaces/'.self::WORKSPACE.'/repository', $prepared->repositoryPath());
        $this->assertSame(self::CONTAINER, $prepared->containerId);
        $this->assertSame('1f0c9c3b1f0c', $prepared->shortContainerId());
        $this->assertSame('/workspaces/repository', $prepared->containerWorkspaceFolder);
    }

    public function test_the_container_workspace_path_is_not_assumed_to_be_the_host_path(): void
    {
        $prepared = $this->prepared();

        $this->assertNotSame($prepared->repositoryPath(), $prepared->containerWorkspaceFolder);
    }

    public function test_it_holds_the_workspace_rather_than_replacing_it(): void
    {
        $prepared = $this->prepared();

        // The checkout outlives every environment provisioned from it, so the
        // source description is carried, not copied or superseded.
        $this->assertInstanceOf(Workspace::class, $prepared->workspace);
        $this->assertSame('factory/'.self::WORKSPACE, $prepared->workspace->branch);
    }

    public function test_it_carries_what_a_later_invocation_needs_to_address_the_environment(): void
    {
        $prepared = $this->prepared();

        $this->assertSame([
            DevContainers::WORKSPACE_LABEL => self::WORKSPACE,
            DevContainers::FOLDER_LABEL => $prepared->repositoryPath(),
        ], $prepared->idLabels);
        $this->assertSame('factory-'.strtolower(self::WORKSPACE), $prepared->composeProject);
    }

    public function test_the_object_contains_only_the_fields_it_declares(): void
    {
        $this->assertSame([
            'workspace',
            'containerId',
            'containerWorkspaceFolder',
            'remoteUser',
            'configPath',
            'idLabels',
            'composeProject',
            'readiness',
            'strategyExecutionId',
        ], array_keys(get_object_vars($this->prepared())));
    }

    #[DataProvider('secretShapes')]
    public function test_nothing_token_shaped_survives_into_a_serialised_prepared_workspace(string $needle): void
    {
        $this->assertStringNotContainsString($needle, serialize($this->prepared()));
        $this->assertStringNotContainsString($needle, (string) json_encode($this->prepared()));
    }

    public static function secretShapes(): array
    {
        return [
            'a classic PAT' => ['ghp_'],
            'a fine-grained PAT' => ['github_pat_'],
            'an access token field' => ['access_token'],
            'a credential in a URL' => ['@github.com'],
            'an application key' => ['base64:'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Identity
    |--------------------------------------------------------------------------
    */

    #[DataProvider('workspaceIdentifiers')]
    public function test_only_a_generated_ulid_is_a_workspace_identifier(string $candidate, bool $expected): void
    {
        $this->assertSame($expected, Workspace::isWorkspaceId($candidate));
    }

    public static function workspaceIdentifiers(): array
    {
        return [
            'a ULID' => ['01JF8Z4K3M7Q0X9V2T6B5N1C4D', true],
            'lowercase' => ['01jf8z4k3m7q0x9v2t6b5n1c4d', false],
            'a path' => ['/srv/factory/workspaces/01JF8Z4K3M7Q0X9V2T6B5N1C4D', false],
            'a traversal' => ['../../etc', false],
            'a container ID' => [self::CONTAINER, false],
            'a UUID' => ['9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d', false],
            'too short' => ['01JF8Z4K3M7Q0X9V2T6B5N1C4', false],
            'excluded letters' => ['01JF8Z4K3M7Q0X9V2T6B5N1CIL', false],
            'nothing' => ['', false],
        ];
    }

    public function test_every_workspace_gets_its_own_docker_compose_project(): void
    {
        $first = DevContainers::composeProject('01JF8Z4K3M7Q0X9V2T6B5N1C4D');
        $second = DevContainers::composeProject('01JF8Z4K3M7Q0X9V2T6B5N1C4E');

        $this->assertNotSame($first, $second);

        // Compose lowercases project names and strips everything outside
        // "[a-z0-9_-]", so the name has to survive that unchanged.
        foreach ([$first, $second] as $project) {
            $this->assertSame($project, strtolower(preg_replace('/[^-_a-z0-9]/', '', $project)));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | CommandResult
    |--------------------------------------------------------------------------
    */

    public function test_a_command_result_reports_success_only_for_a_zero_exit_code(): void
    {
        $this->assertTrue((new CommandResult(['true'], 0, '', ''))->successful());
        $this->assertFalse((new CommandResult(['false'], 1, '', ''))->successful());
        $this->assertTrue((new CommandResult(['false'], 1, '', ''))->failed());
    }

    /*
    |--------------------------------------------------------------------------
    | EnvironmentRelease
    |--------------------------------------------------------------------------
    */

    public function test_a_release_that_removed_nothing_says_so(): void
    {
        $this->assertFalse((new EnvironmentRelease(self::WORKSPACE, [], [], [], []))->removedAnything());
        $this->assertTrue((new EnvironmentRelease(self::WORKSPACE, ['abc'], [], [], []))->removedAnything());

        // Retaining something for manual cleanup is not removing it.
        $this->assertFalse((new EnvironmentRelease(self::WORKSPACE, [], [], [], ['volume x']))->removedAnything());
    }

    private function prepared(): PreparedWorkspace
    {
        $path = '/srv/factory/workspaces/'.self::WORKSPACE;

        return new PreparedWorkspace(
            workspace: new Workspace(
                id: self::WORKSPACE,
                repositoryId: '01JF8Z4K3M7Q0X9V2T6B5N1C4E',
                path: $path,
                repositoryPath: $path.'/repository',
                reference: 'main',
                commit: '1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b',
                branch: 'factory/'.self::WORKSPACE,
            ),
            containerId: self::CONTAINER,
            containerWorkspaceFolder: '/workspaces/repository',
            remoteUser: 'vscode',
            configPath: $path.'/repository/.devcontainer/devcontainer.json',
            idLabels: [
                DevContainers::WORKSPACE_LABEL => self::WORKSPACE,
                DevContainers::FOLDER_LABEL => $path.'/repository',
            ],
            composeProject: DevContainers::composeProject(self::WORKSPACE),
            readiness: ['the development container is running'],
        );
    }
}
