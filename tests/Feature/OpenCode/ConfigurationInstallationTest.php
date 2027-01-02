<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Installing the approved configuration into one prepared development
 * environment.
 *
 * The workspace, its checkout and the configuration documents are real;
 * Docker is faked, because the suite must pass on a host with neither Docker
 * nor a built container. What is asserted is everything on the Factory's side
 * of that boundary: what is refused before anything is transferred, who
 * installs, where it lands, what is verified afterwards, what repetition does,
 * and what is deliberately left alone.
 */
class ConfigurationInstallationTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const SYSTEM_PATH = '/etc/opencode/opencode.json';

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        app(OpenCodeInstallation::class)->install($this->prepared);

        // Provisioning and runtime installation are the fixture, not the
        // subject: every assertion below is about *configuration*.
        $this->invocations = [];
        $this->containerCommands = [];
        $this->containerTransfers = [];
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    private function configuration(): OpenCodeConfiguration
    {
        return app(OpenCodeConfiguration::class);
    }

    /*
    |--------------------------------------------------------------------------
    | A successful installation
    |--------------------------------------------------------------------------
    */

    public function test_it_installs_the_approved_configuration_and_reports_what_it_installed(): void
    {
        $service = $this->configuration();
        $approved = $service->approved();

        $configured = $service->configure($this->prepared);

        $this->assertSame($this->workspace->id, $configured->workspaceId);
        $this->assertSame($this->prepared->containerId, $configured->containerId);
        $this->assertSame('2.7.0', $configured->version);
        $this->assertSame(self::SYSTEM_PATH, $configured->systemPath);
        $this->assertSame($approved->installedDigest(), $configured->configurationDigest);
        $this->assertSame($service->fingerprintOf($approved), $configured->fingerprint);
        $this->assertSame(['deepseek'], $configured->providers);
        $this->assertSame('deepseek/deepseek-flash#non-thinking', $configured->defaultModel);
        $this->assertFalse($configured->reused);
    }

    public function test_the_configuration_is_installed_root_owned_and_world_readable(): void
    {
        $this->configuration()->configure($this->prepared);

        $file = $this->containerFileAt(self::SYSTEM_PATH);

        $this->assertNotNull($file);
        $this->assertSame('root:root', $file['owner']);
        $this->assertSame('644', $file['mode']);
    }

    public function test_it_is_staged_and_moved_into_place_rather_than_written_over(): void
    {
        $this->configuration()->configure($this->prepared);

        $this->assertSame(
            [[
                dirname($this->configuration()->recordPath($this->prepared)).'/.opencode.json.outgoing',
                $this->prepared->containerId.':/etc/opencode/.opencode.json.incoming',
            ]],
            $this->transfers(),
        );
    }

    public function test_only_the_privileged_steps_use_root(): void
    {
        $this->configuration()->configure($this->prepared);

        foreach ($this->commandsAs('root') as $command) {
            $script = implode("\n", $command);

            $this->assertTrue(
                str_contains($script, '/etc/opencode')
                    || str_contains($script, '/opt/factory/state')
                    || str_contains($script, 'chmod 0700'),
                'root ran something other than the configuration and state installation: '.$script,
            );
        }

        $this->assertNotSame([], $this->commandsAs('vscode'));
    }

    public function test_nothing_unrelated_under_etc_is_touched(): void
    {
        $this->configuration()->configure($this->prepared);

        foreach ($this->commandsAs('root') as $command) {
            foreach ($command as $argument) {
                // "/etc" itself is examined — it must not be a symbolic
                // link — and never created, owned, moved or written to.
                if (str_starts_with((string) $argument, '/etc') && $argument !== '/etc') {
                    $this->assertStringStartsWith('/etc/opencode', (string) $argument);
                }
            }
        }
    }

    public function test_the_installed_configuration_contains_no_credential_value(): void
    {
        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = 'synthetic-canary-value';

        try {
            $this->configuration()->configure($this->prepared);

            $snapshot = (string) file_get_contents($this->configuration()->snapshotPath($this->prepared));

            $this->assertStringNotContainsString('synthetic-canary-value', $snapshot);
            $this->assertStringContainsString('{env:FACTORY_ENGINEERING_DEEPSEEK_API_KEY}', $snapshot);

            foreach ($this->containerCommands as $invocation) {
                $this->assertStringNotContainsString('synthetic-canary-value', implode("\n", $invocation['command']));
            }
        } finally {
            unset($_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY']);
        }
    }

    public function test_an_invalid_configuration_is_refused_before_anything_is_transferred(): void
    {
        $this->approveConfiguration($this->configurationWith('model', 'mystery/model'));

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('unresolvable_model', $e->type);
            $this->assertSame([], $this->transfers());
            $this->assertNull($this->containerFileAt(self::SYSTEM_PATH));

            return;
        }

        $this->fail('An invalid configuration was installed.');
    }

    /*
    |--------------------------------------------------------------------------
    | The workspace's own record
    |--------------------------------------------------------------------------
    */

    public function test_it_records_the_configuration_beside_the_workspace_and_not_inside_the_checkout(): void
    {
        $configured = $this->configuration()->configure($this->prepared);

        $record = $this->workspace->path.'/opencode/configuration.json';

        $this->assertFileExists($record);
        $this->assertStringNotContainsString($this->workspace->repositoryPath, $record);

        $this->assertSame([
            'workspace_id' => $this->workspace->id,
            'container_id' => $this->prepared->containerId,
            'version' => '2.7.0',
            'executable_sha256' => $configured->executableSha256,
            'system_path' => self::SYSTEM_PATH,
            'configuration_sha256' => $configured->configurationDigest,
            'fingerprint' => $configured->fingerprint,
            'state' => $configured->state,
            'providers' => ['deepseek'],
            'agents' => [
                'factory-primary' => 'primary',
                'factory-explorer' => 'subagent',
                'factory-reviewer' => 'subagent',
            ],
            'default_model' => 'deepseek/deepseek-flash#non-thinking',
            'small_model' => 'deepseek/deepseek-flash#non-thinking',
        ], collect(json_decode((string) file_get_contents($record), true))->except('configured_at')->all());
    }

    public function test_it_keeps_a_credential_free_snapshot_of_what_was_installed(): void
    {
        $configured = $this->configuration()->configure($this->prepared);

        $snapshot = $this->configuration()->snapshotPath($this->prepared);

        $this->assertFileExists($snapshot);
        $this->assertSame($configured->configurationDigest, hash_file('sha256', $snapshot));
        $this->assertStringNotContainsString($this->workspace->repositoryPath, $snapshot);
    }

    /*
    |--------------------------------------------------------------------------
    | Native state directories
    |--------------------------------------------------------------------------
    */

    public function test_it_prepares_native_state_directories_the_development_user_can_write(): void
    {
        $configured = $this->configuration()->configure($this->prepared);

        $this->assertSame([
            'home' => '/opt/factory/state/opencode/home',
            'config' => '/opt/factory/state/opencode/config',
            'data' => '/opt/factory/state/opencode/data',
            'cache' => '/opt/factory/state/opencode/cache',
            'state' => '/opt/factory/state/opencode/state',
        ], $configured->state);

        $this->assertSame([
            'home' => 'vscode',
            'config' => 'vscode',
            'data' => 'vscode',
            'cache' => 'vscode',
            'state' => 'vscode',
        ], $this->containerState());
    }

    public function test_native_state_lives_outside_the_repository_checkout(): void
    {
        $configured = $this->configuration()->configure($this->prepared);

        foreach ($configured->state as $path) {
            $this->assertStringStartsNotWith($this->prepared->containerWorkspaceFolder, $path);
            $this->assertStringStartsWith('/opt/factory/state/', $path);
        }
    }

    public function test_repeated_configuration_does_not_disturb_existing_session_data(): void
    {
        $this->configuration()->configure($this->prepared);

        // Something the runtime wrote, which repeated configuration must not
        // remove, replace or re-own.
        $this->containerFile('/opt/factory/state/opencode/data/opencode/opencode.db', 'sessions', 'vscode:vscode', '600');

        $this->configuration()->configure($this->prepared);

        $this->assertSame(
            ['sha256' => hash('sha256', 'sessions'), 'owner' => 'vscode:vscode', 'mode' => '600'],
            $this->containerFileAt('/opt/factory/state/opencode/data/opencode/opencode.db'),
        );
    }

    public function test_state_directories_that_cannot_be_prepared_are_reported(): void
    {
        $this->fakeContainer(['failures' => ['state']]);

        $this->expectExceptionMessageMatches('/native OpenCode state directories could not be prepared/');

        $this->configuration()->configure($this->prepared);
    }

    /*
    |--------------------------------------------------------------------------
    | Idempotence and deliberate change
    |--------------------------------------------------------------------------
    */

    public function test_repeating_an_identical_configuration_transfers_nothing(): void
    {
        $this->configuration()->configure($this->prepared);
        $this->containerTransfers = [];

        $again = $this->configuration()->configure($this->prepared);

        $this->assertTrue($again->reused);
        $this->assertSame([], $this->transfers());
    }

    public function test_a_deliberately_changed_baseline_is_installed(): void
    {
        $first = $this->configuration()->configure($this->prepared);

        $this->approveConfiguration($this->configurationWith('agent.factory-primary.prompt', 'A deliberately different instruction.'));

        $second = $this->configuration()->configure($this->prepared);

        $this->assertFalse($second->reused);
        $this->assertNotSame($first->configurationDigest, $second->configurationDigest);
        $this->assertNotSame($first->fingerprint, $second->fingerprint);
        $this->assertSame($second->configurationDigest, $this->containerFileAt(self::SYSTEM_PATH)['sha256']);
    }

    public function test_the_pinned_runtime_version_is_preserved_and_never_upgraded(): void
    {
        $this->configuration()->configure($this->prepared);

        // The only thing transferred is the configuration; the pinned
        // executable is neither replaced nor upgraded.
        foreach ($this->transfers() as [$source, $destination]) {
            $this->assertStringNotContainsString('/opt/factory/bin', $destination);
        }

        $this->assertSame('2.7.0', $this->configuration()->inspect($this->prepared)->version);
        $this->assertSame(
            hash('sha256', 'the-executable'),
            $this->containerFileAt('/opt/factory/bin/opencode')['sha256'],
        );
    }

    public function test_two_workspaces_are_configured_independently(): void
    {
        $first = $this->configuration()->configure($this->prepared);

        // A second prepared environment, which is a second container: the
        // feasibility study found both workspaces producing the *same* native
        // project identifier, because every Factory checkout is mounted at the
        // same path, so isolation rests on separate state in separate
        // containers and never on native project identity.
        $second = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($second);
        $this->fakeDevContainerTooling($second, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $prepared = (new DevContainers)->provision($second);

        // The fake holds one container filesystem, so the second container is
        // given the empty state a newly prepared one has.
        $this->fakeContainer['files'] = [];
        $this->fakeContainer['state'] = [];

        app(OpenCodeInstallation::class)->install($prepared);

        $other = $this->configuration()->configure($prepared);

        $this->assertNotSame($first->workspaceId, $other->workspaceId);
        $this->assertNotSame($first->containerId, $other->containerId);

        // Same configuration, so the same fingerprint — it describes the
        // configuration, not the container.
        $this->assertSame($first->fingerprint, $other->fingerprint);

        // Separate records, each beside its own workspace, each naming its own
        // container, and each workspace's native state belongs to its own
        // container.
        $this->assertFileExists($this->configuration()->recordPath($this->prepared));
        $this->assertFileExists($this->configuration()->recordPath($prepared));

        $this->assertSame(
            $first->containerId,
            json_decode((string) file_get_contents($this->configuration()->recordPath($this->prepared)), true)['container_id'],
        );
        $this->assertSame(
            $other->containerId,
            json_decode((string) file_get_contents($this->configuration()->recordPath($prepared)), true)['container_id'],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | What is refused
    |--------------------------------------------------------------------------
    */

    public function test_a_prepared_environment_whose_identity_cannot_be_confirmed_is_refused(): void
    {
        // The container identity comes from the Factory's own persisted record
        // and is re-confirmed with Docker; nothing is accepted from a caller.
        $impostor = new PreparedWorkspace(
            workspace: $this->prepared->workspace,
            containerId: str_repeat('a', 64),
            containerWorkspaceFolder: $this->prepared->containerWorkspaceFolder,
            remoteUser: $this->prepared->remoteUser,
            configPath: $this->prepared->configPath,
            idLabels: $this->prepared->idLabels,
            composeProject: $this->prepared->composeProject,
            readiness: $this->prepared->readiness,
        );

        try {
            $this->configuration()->configure($impostor);
        } catch (WorkspaceException $e) {
            $this->assertSame('container_identity_not_confirmed', $e->type);
            $this->assertSame([], $this->transfers());

            return;
        }

        $this->fail('A container identity Docker does not confirm was configured.');
    }

    public function test_an_unmanaged_existing_configuration_is_refused_and_left_alone(): void
    {
        $this->containerFile(self::SYSTEM_PATH, '{"someone":"else"}', 'root:root', '644');

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('unmanaged_configuration', $e->type);
            $this->assertSame(hash('sha256', '{"someone":"else"}'), $this->containerFileAt(self::SYSTEM_PATH)['sha256']);
            $this->assertSame([], $this->transfers());

            return;
        }

        $this->fail('An unmanaged configuration was overwritten.');
    }

    public function test_an_unexpectedly_modified_configuration_is_reported_not_repaired(): void
    {
        $this->configuration()->configure($this->prepared);

        $this->containerFile(self::SYSTEM_PATH, '{"tampered":true}', 'root:root', '644');

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('configuration_modified', $e->type);
            $this->assertSame(hash('sha256', '{"tampered":true}'), $this->containerFileAt(self::SYSTEM_PATH)['sha256']);

            return;
        }

        $this->fail('A modified configuration was silently replaced.');
    }

    public function test_a_record_with_no_configuration_in_the_container_is_reported(): void
    {
        $this->configuration()->configure($this->prepared);

        $this->fakeContainer['files'] = array_diff_key($this->fakeContainer['files'], [self::SYSTEM_PATH => true]);

        $this->expectExceptionMessageMatches('/A record is not proof that a file exists/');

        $this->configuration()->configure($this->prepared);
    }

    public function test_an_unsafe_destination_path_is_refused(): void
    {
        $this->fakeContainer(['symlinks' => [self::SYSTEM_PATH]]);

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('unsafe_configuration_path', $e->type);

            return;
        }

        $this->fail('A symbolic link was followed.');
    }

    public function test_a_redirected_configuration_directory_is_refused(): void
    {
        $this->fakeContainer(['symlinks' => ['/etc/opencode']]);

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('unsafe_configuration_path', $e->type);
            $this->assertSame([], $this->transfers());

            return;
        }

        $this->fail('A redirected configuration directory was followed.');
    }

    public function test_configuration_is_refused_while_a_runtime_is_running(): void
    {
        $this->fakeContainer(['service' => true]);

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('stray_service', $e->type);
            $this->assertSame([], $this->transfers());

            return;
        }

        $this->fail('A configuration was installed while a runtime was running.');
    }

    public function test_configuration_is_refused_when_the_runtime_state_cannot_be_established(): void
    {
        $this->fakeContainer(['procfs' => false]);

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
            $this->assertSame([], $this->transfers());

            return;
        }

        $this->fail('An unestablished runtime state was read as an absent one.');
    }

    public function test_a_workspace_with_no_installed_runtime_reports_the_missing_prerequisite(): void
    {
        $this->fakeContainer['files'] = [];
        @unlink($this->workspace->path.'/opencode/installation.json');

        try {
            $this->configuration()->configure($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_not_installed', $e->type);
            $this->assertSame([], $this->transfers());

            return;
        }

        $this->fail('A configuration was installed without a runtime, or a runtime was installed to make it possible.');
    }

    /*
    |--------------------------------------------------------------------------
    | Inspection
    |--------------------------------------------------------------------------
    */

    public function test_an_unconfigured_workspace_is_a_normal_answer(): void
    {
        $this->assertNull($this->configuration()->inspect($this->prepared));
    }

    public function test_inspection_reports_what_is_installed_and_changes_nothing(): void
    {
        $configured = $this->configuration()->configure($this->prepared);

        $this->containerTransfers = [];
        $this->containerCommands = [];

        $inspected = $this->configuration()->inspect($this->prepared);

        $this->assertSame($configured->configurationDigest, $inspected->configurationDigest);
        $this->assertSame($configured->fingerprint, $inspected->fingerprint);
        $this->assertTrue($inspected->reused);
        $this->assertSame([], $this->transfers());
        $this->assertSame([], $this->commandsAs('root'));
    }

    public function test_inspection_reports_an_unmanaged_configuration(): void
    {
        $this->containerFile(self::SYSTEM_PATH, '{"someone":"else"}', 'root:root', '644');

        try {
            $this->configuration()->inspect($this->prepared);
        } catch (OpenCodeException $e) {
            $this->assertSame('unmanaged_configuration', $e->type);

            return;
        }

        $this->fail('An unmanaged configuration was adopted.');
    }

    /*
    |--------------------------------------------------------------------------
    | What configuration does not touch
    |--------------------------------------------------------------------------
    */

    public function test_the_repository_checkout_is_not_modified(): void
    {
        $before = $this->checkoutState();

        $this->configuration()->configure($this->prepared);

        $this->assertSame($before, $this->checkoutState());
    }

    public function test_no_repository_owned_file_is_read_or_written(): void
    {
        $this->configuration()->configure($this->prepared);

        foreach ($this->containerCommands as $invocation) {
            $script = implode("\n", $invocation['command']);

            $this->assertStringNotContainsString($this->prepared->containerWorkspaceFolder, $script);
            $this->assertStringNotContainsString('devcontainer.json', $script);
            $this->assertStringNotContainsString('AGENTS.md', $script);
        }
    }

    public function test_no_server_is_started_and_no_model_is_invoked(): void
    {
        $this->configuration()->configure($this->prepared);

        foreach ($this->containerCommands as $invocation) {
            $script = implode("\n", $invocation['command']);

            foreach (['serve', 'service', ' run ', 'api ', '--server', '--port', 'auth login'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $script);
            }
        }
    }

    public function test_configuration_does_not_provision_release_or_rebuild_anything(): void
    {
        $this->configuration()->configure($this->prepared);

        $this->assertSame([], $this->invocationsContaining("'devcontainer' 'up'"));
        $this->assertSame([], $this->invocationsContaining("'docker' 'rm'"));
        $this->assertSame([], $this->invocationsContaining("'docker' 'stop'"));
    }

    /** The checkout's commit, branch, working tree state and every file in it. */
    private function checkoutState(): array
    {
        $files = [];
        $directory = new \RecursiveDirectoryIterator($this->workspace->repositoryPath, \FilesystemIterator::SKIP_DOTS);

        foreach (new \RecursiveIteratorIterator($directory) as $file) {
            $files[] = $file->getPathname();
        }

        sort($files);

        return [
            'commit' => $this->inCheckout(['rev-parse', 'HEAD']),
            'branch' => $this->inCheckout(['rev-parse', '--abbrev-ref', 'HEAD']),
            'status' => $this->inCheckout(['status', '--porcelain']),
            'files' => $files,
        ];
    }

    private function inCheckout(array $arguments): string
    {
        exec('git -C '.escapeshellarg($this->workspace->repositoryPath).' '
            .implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1', $output);

        return trim(implode("\n", $output));
    }
}
