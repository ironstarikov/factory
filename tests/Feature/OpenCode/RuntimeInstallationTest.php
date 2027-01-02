<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\DistributionTarget;
use App\OpenCode\OpenCodeDistribution;
use App\OpenCode\OpenCodeException;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Installing the verified runtime into one prepared development environment.
 *
 * The workspace, its checkout, its working branch and the host artifact cache
 * are all real; Docker is faked, because the suite must pass on a host with
 * neither Docker nor a built container. What is asserted is everything on the
 * Factory's side of that boundary: which identity is addressed, what is
 * refused before anything is transferred, who installs, who executes, what is
 * verified afterwards, and what is deliberately left alone.
 */
class RuntimeInstallationTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    private string $archive;

    protected function setUp(): void
    {
        parent::setUp();

        $this->archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $this->archive]);
        $this->fakeDownload($this->archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        // Provisioning is the fixture, not the subject: every assertion below
        // is about what *installing* a runtime does.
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

    /*
    |--------------------------------------------------------------------------
    | A successful installation
    |--------------------------------------------------------------------------
    */

    public function test_it_installs_the_approved_runtime_and_reports_what_it_installed(): void
    {
        $runtime = $this->installation()->install($this->prepared);

        $this->assertSame($this->workspace->id, $runtime->workspaceId);
        $this->assertSame($this->prepared->containerId, $runtime->containerId);
        $this->assertSame('2.7.0', $runtime->version);
        $this->assertSame('linux-arm64', $runtime->target->name());
        $this->assertSame(hash('sha256', 'the-executable'), $runtime->executableSha256);
        $this->assertSame('/opt/factory/bin/opencode', $runtime->path);
        $this->assertSame('vscode', $runtime->developmentUser);
        $this->assertFalse($runtime->reused);
    }

    public function test_the_verified_host_artifact_is_what_is_transferred(): void
    {
        $artifact = (new OpenCodeDistribution)->fetch(DistributionTarget::parse('linux-arm64'));

        $this->installation()->install($this->prepared);

        $this->assertSame([[$artifact->path, $this->prepared->containerId.':/opt/factory/bin/.opencode.incoming']], $this->transfers());
    }

    public function test_the_executable_is_installed_root_owned_and_executable(): void
    {
        $this->installation()->install($this->prepared);

        $this->assertSame(
            ['sha256' => hash('sha256', 'the-executable'), 'owner' => 'root:root', 'mode' => '755'],
            $this->containerFileAt('/opt/factory/bin/opencode'),
        );
    }

    public function test_only_the_placement_of_the_executable_uses_root(): void
    {
        $this->installation()->install($this->prepared);

        foreach ($this->commandsAs('root') as $command) {
            $script = implode("\n", $command);

            $this->assertTrue(
                str_contains($script, 'unsafe=symlink') || str_contains($script, 'fail=staged'),
                'Root was used for something other than preparing and placing the runtime: '.$script,
            );
            $this->assertStringContainsString('/opt/factory', $script);
        }
    }

    public function test_the_executable_is_run_as_the_existing_development_user_and_never_as_root(): void
    {
        $this->installation()->install($this->prepared);

        $executions = array_filter(
            $this->commandsAs('vscode'),
            fn (array $command) => ($command[0] ?? '') === '/opt/factory/bin/opencode',
        );

        $this->assertCount(1, $executions);
        $this->assertSame(['/opt/factory/bin/opencode', '--version'], array_values($executions)[0]);

        foreach ($this->commandsAs('root') as $command) {
            $this->assertNotSame('/opt/factory/bin/opencode', $command[0] ?? '');
        }
    }

    public function test_automatic_updates_are_disabled_on_every_invocation_of_the_runtime(): void
    {
        $this->installation()->install($this->prepared);

        $executions = $this->invocationsContaining("'/opt/factory/bin/opencode' '--version'");

        $this->assertNotSame([], $executions);

        foreach ($executions as $invocation) {
            $this->assertContains('OPENCODE_DISABLE_AUTOUPDATE', $invocation['arguments']);
            $this->assertSame('1', $invocation['environment']['OPENCODE_DISABLE_AUTOUPDATE'] ?? null);
        }
    }

    public function test_the_disable_autoupdate_value_is_delivered_by_name_and_not_in_an_argument(): void
    {
        $this->installation()->install($this->prepared);

        foreach ($this->invocationsContaining("'docker' 'exec'") as $invocation) {
            $this->assertStringNotContainsString('OPENCODE_DISABLE_AUTOUPDATE=1', $invocation['command']);
        }
    }

    public function test_the_verification_establishes_the_version_the_digest_and_the_absence_of_a_service(): void
    {
        $runtime = $this->installation()->install($this->prepared);

        $this->assertContains('its digest inside the container matches the host artifact', $runtime->verified);
        $this->assertContains('it reports version 2.7.0', $runtime->verified);
        $this->assertContains('no OpenCode service is left running in the container', $runtime->verified);
        $this->assertContains('the development user [vscode] executed it', $runtime->verified);
    }

    public function test_it_records_the_installation_beside_the_workspace_and_not_inside_the_checkout(): void
    {
        $runtime = $this->installation()->install($this->prepared);

        $manifest = $this->workspace->path.'/opencode/installation.json';

        $this->assertFileExists($manifest);
        $this->assertStringStartsWith($this->workspace->path.'/', $manifest);
        $this->assertStringNotContainsString($this->workspace->repositoryPath, $manifest);

        $this->assertSame([
            'workspace_id' => $this->workspace->id,
            'container_id' => $this->prepared->containerId,
            'version' => '2.7.0',
            'target' => 'linux-arm64',
            'executable_sha256' => $runtime->executableSha256,
            'path' => '/opt/factory/bin/opencode',
            'development_user' => 'vscode',
            'asset' => 'opencode-linux-arm64.tar.gz',
            'archive_sha256' => hash('sha256', $this->archive),
        ], collect(json_decode((string) file_get_contents($manifest), true))->except('installed_at')->all());
    }

    /*
    |--------------------------------------------------------------------------
    | What installation does not touch
    |--------------------------------------------------------------------------
    */

    public function test_the_repository_checkout_is_not_modified(): void
    {
        $before = $this->checkoutState();
        $status = $this->inCheckout(['status', '--porcelain']);

        $this->installation()->install($this->prepared);

        $this->assertSame($before, $this->checkoutState());
        $this->assertSame($status, $this->inCheckout(['status', '--porcelain']));
    }

    public function test_no_repository_owned_file_is_read_or_written_during_installation(): void
    {
        $this->installation()->install($this->prepared);

        foreach ($this->containerCommandScripts() as $script) {
            $this->assertStringNotContainsString($this->prepared->containerWorkspaceFolder, $script);
            $this->assertStringNotContainsString('devcontainer.json', $script);
            $this->assertStringNotContainsString('package.json', $script);
            $this->assertStringNotContainsString('.git', $script);
        }
    }

    public function test_installation_does_not_provision_release_or_rebuild_anything(): void
    {
        $this->installation()->install($this->prepared);

        $this->assertSame([], $this->invocationsContaining("'devcontainer' 'up'"));
        $this->assertSame([], $this->invocationsContaining("'docker' 'rm'"));
        $this->assertSame([], $this->invocationsContaining("'docker' 'stop'"));
    }

    public function test_no_model_is_invoked_and_no_server_is_started(): void
    {
        $this->installation()->install($this->prepared);

        foreach ($this->containerCommandScripts() as $script) {
            foreach (['serve', 'service', ' run ', 'api ', '--server', '--port', 'auth login'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $script);
            }
        }
    }

    public function test_no_credential_reaches_the_container(): void
    {
        $this->installation()->install($this->prepared);

        foreach ($this->invocationsContaining("'docker'") as $invocation) {
            foreach (['GH_TOKEN', 'GITHUB_TOKEN', 'OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'APP_KEY'] as $secret) {
                $this->assertNotContains($secret, $invocation['arguments']);
                $this->assertFalse($invocation['environment'][$secret] ?? false);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Idempotence
    |--------------------------------------------------------------------------
    */

    public function test_installing_twice_reuses_the_existing_installation(): void
    {
        $first = $this->installation()->install($this->prepared);

        $this->containerTransfers = [];
        $second = $this->installation()->install($this->prepared);

        $this->assertTrue($second->reused);
        $this->assertSame($first->executableSha256, $second->executableSha256);
        $this->assertSame($first->installedAt, $second->installedAt);
        $this->assertSame([], $this->transfers());
    }

    public function test_a_reused_installation_is_still_verified_rather_than_taken_on_trust(): void
    {
        $this->installation()->install($this->prepared);

        $runtime = $this->installation()->install($this->prepared);

        $this->assertContains('it reports version 2.7.0', $runtime->verified);
        $this->assertStringContainsString('the executable digest matches the recorded', implode("\n", $runtime->verified));
    }

    public function test_a_recorded_installation_whose_executable_is_gone_is_reported_not_reinstalled(): void
    {
        $this->installation()->install($this->prepared);

        unset($this->fakeContainer['files']['/opt/factory/bin/opencode']);
        $this->containerTransfers = [];

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A missing executable must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('installation_missing', $e->type);
            $this->assertStringContainsString('A manifest is not proof', $e->getMessage());
        }

        $this->assertSame([], $this->transfers());
    }

    public function test_an_executable_that_has_been_modified_since_installation_is_refused(): void
    {
        $this->installation()->install($this->prepared);

        $this->containerFile('/opt/factory/bin/opencode', 'something else entirely');

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A modified runtime must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('executable_digest_mismatch', $e->type);
            $this->assertStringContainsString('left in place for inspection', $e->getMessage());
        }

        // Nothing was repaired: what is there is still what was found.
        $this->assertSame(
            hash('sha256', 'something else entirely'),
            $this->containerFileAt('/opt/factory/bin/opencode')['sha256'],
        );
    }

    public function test_an_unrecorded_pre_existing_installation_is_never_adopted_or_overwritten(): void
    {
        $this->containerFile('/opt/factory/bin/opencode', 'somebody-elses-opencode');

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An unrecorded runtime must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('unexpected_installation', $e->type);
        }

        $this->assertSame(
            hash('sha256', 'somebody-elses-opencode'),
            $this->containerFileAt('/opt/factory/bin/opencode')['sha256'],
        );
        $this->assertSame([], $this->transfers());
    }

    public function test_a_runtime_installed_for_another_container_is_not_claimed(): void
    {
        $this->installation()->install($this->prepared);

        // The same workspace, provisioned again: a new container, and a record
        // that describes the old one.
        $manifest = $this->workspace->path.'/opencode/installation.json';
        $recorded = json_decode((string) file_get_contents($manifest), true);
        $recorded['container_id'] = str_repeat('b', 64);
        file_put_contents($manifest, (string) json_encode($recorded));

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('did not install');

        $this->installation()->install($this->prepared);
    }

    public function test_a_concurrent_installation_into_one_workspace_is_refused(): void
    {
        $directory = $this->workspace->path.'/opencode';
        mkdir($directory, 0o700, true);

        $other = fopen($directory.'/.lock', 'c');
        flock($other, LOCK_EX);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A concurrent installation must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('installation_busy', $e->type);
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }

        $this->assertSame([], $this->transfers());
    }

    /*
    |--------------------------------------------------------------------------
    | Version pinning
    |--------------------------------------------------------------------------
    */

    public function test_approving_a_newer_release_does_not_upgrade_an_existing_workspace(): void
    {
        $this->installation()->install($this->prepared);

        // The administrator approves 2.8.0; this workspace keeps 2.7.0.
        $newer = $this->releaseArchive('a-newer-executable');
        $this->approveRelease(['linux-arm64' => $newer], version: '2.8.0');
        $this->fakeDownload($newer);
        $this->containerTransfers = [];

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An implicit upgrade must not happen.');
        } catch (OpenCodeException $e) {
            $this->assertSame('pinned_to_another_version', $e->type);
            $this->assertStringContainsString('native session data may depend on it', $e->getMessage());
        }

        $this->assertSame([], $this->transfers());
        $this->assertSame(
            hash('sha256', 'the-executable'),
            $this->containerFileAt('/opt/factory/bin/opencode')['sha256'],
        );
        Http::assertNothingSent();
    }

    public function test_an_executable_reporting_a_version_other_than_the_expected_one_is_refused(): void
    {
        $this->fakeContainer(['version' => 'opencode v1.19.6']);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A version mismatch must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('version_mismatch', $e->type);
            $this->assertStringContainsString('not the approved release', $e->getMessage());
        }
    }

    public function test_an_executable_that_reports_no_version_is_refused(): void
    {
        $this->fakeContainer(['version' => 'command not found']);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('no recognisable version');

        $this->installation()->install($this->prepared);
    }

    /*
    |--------------------------------------------------------------------------
    | Identity, platform and destination
    |--------------------------------------------------------------------------
    */

    public function test_the_container_identity_is_reconfirmed_with_docker_before_anything_is_transferred(): void
    {
        $this->installation()->install($this->prepared);

        $inspections = $this->invocationsContaining("'docker' 'inspect'");

        $this->assertNotSame([], $inspections);
        $this->assertContains($this->prepared->containerId, end($inspections)['arguments']);
    }

    public function test_a_container_that_is_no_longer_this_workspaces_is_refused(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => function (array $arguments) {
                if (($arguments[1] ?? '') === 'inspect') {
                    return Process::result((string) json_encode([
                        'Id' => $this->prepared->containerId,
                        'State' => ['Running' => true],
                        'Config' => ['Labels' => [DevContainers::WORKSPACE_LABEL => str_repeat('A', 26)]],
                    ]));
                }

                return $this->answerContainer($arguments);
            },
        ]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A container that is not this workspace\'s must be refused.');
        } catch (WorkspaceException $e) {
            $this->assertSame('container_identity_not_confirmed', $e->type);
        }

        $this->assertSame([], $this->transfers());
    }

    public function test_a_container_that_is_not_running_is_refused_rather_than_replaced(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => function (array $arguments) {
                if (($arguments[1] ?? '') === 'inspect') {
                    return Process::result((string) json_encode([
                        'Id' => $this->prepared->containerId,
                        'State' => ['Running' => false],
                        'Config' => ['Labels' => [
                            DevContainers::WORKSPACE_LABEL => $this->workspace->id,
                            DevContainers::FOLDER_LABEL => $this->workspace->repositoryPath,
                        ]],
                    ]));
                }

                return $this->answerContainer($arguments);
            },
        ]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A stopped container must be refused.');
        } catch (WorkspaceException $e) {
            $this->assertSame('container_not_running', $e->type);
        }

        $this->assertSame([], $this->invocationsContaining("'devcontainer' 'up'"));
    }

    public function test_a_prepared_environment_with_no_development_user_is_refused(): void
    {
        $prepared = $this->preparedWith(remoteUser: '');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('records none');

        $this->installation()->install($prepared);
    }

    public function test_a_prepared_environment_whose_development_user_is_root_is_refused(): void
    {
        $prepared = $this->preparedWith(remoteUser: 'root');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('does not run OpenCode as root');

        $this->installation()->install($prepared);
    }

    public function test_a_prepared_environment_with_no_usable_container_identity_is_refused(): void
    {
        $prepared = $this->preparedWith(containerId: 'not-a-container');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('no usable container identity');

        $this->installation()->install($prepared);
    }

    public function test_a_prepared_environment_whose_labels_name_another_workspace_is_refused(): void
    {
        $prepared = $this->preparedWith(idLabels: [DevContainers::WORKSPACE_LABEL => str_repeat('A', 26)]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('do not name this workspace');

        $this->installation()->install($prepared);
    }

    public function test_an_unsupported_container_platform_fails_clearly_and_installs_nothing(): void
    {
        $this->fakeContainer(['machine' => 's390x']);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An unsupported platform must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('unsupported_platform', $e->type);
        }

        $this->assertSame([], $this->transfers());
        Http::assertNothingSent();
    }

    public function test_a_container_whose_platform_cannot_be_read_fails_clearly(): void
    {
        $this->fakeContainer(['failures' => ['exec']]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An unreadable platform must be refused.');
        } catch (WorkspaceException|OpenCodeException $e) {
            $this->assertNotSame([], [$e->getMessage()]);
        }

        $this->assertSame([], $this->transfers());
    }

    public function test_the_x64_container_gets_the_x64_artifact_and_not_the_hosts(): void
    {
        $x64 = $this->releaseArchive('the-x64-executable');
        $this->approveRelease(['linux-arm64' => $this->archive, 'linux-x64' => $x64]);
        $this->fakeDownloads([
            'opencode-linux-x64.tar.gz' => $x64,
            'opencode-linux-arm64.tar.gz' => $this->archive,
        ]);
        $this->fakeContainer(['machine' => 'x86_64', 'flags' => 'flags : fpu sse4_2 popcnt avx2']);

        $runtime = $this->installation()->install($this->prepared);

        $this->assertSame('linux-x64', $runtime->target->name());
        $this->assertSame(hash('sha256', 'the-x64-executable'), $runtime->executableSha256);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'opencode-linux-x64.tar.gz'));
    }

    public function test_an_x64_container_without_avx2_gets_the_baseline_artifact(): void
    {
        $baseline = $this->releaseArchive('the-baseline-executable');
        $this->approveRelease(['linux-x64-baseline' => $baseline]);
        $this->fakeDownload($baseline);
        $this->fakeContainer(['machine' => 'x86_64', 'flags' => 'flags : fpu sse4_2 popcnt']);

        $runtime = $this->installation()->install($this->prepared);

        $this->assertSame('linux-x64-baseline', $runtime->target->name());
    }

    public function test_a_musl_container_gets_the_musl_artifact(): void
    {
        $musl = $this->releaseArchive('the-musl-executable');
        $this->approveRelease(['linux-arm64-musl' => $musl]);
        $this->fakeDownload($musl);
        $this->fakeContainer(['libc' => 'musl', 'banner' => 'musl libc (aarch64)']);

        $runtime = $this->installation()->install($this->prepared);

        $this->assertSame('linux-arm64-musl', $runtime->target->name());
    }

    public function test_a_musl_container_without_libstdcxx_is_refused_and_nothing_is_installed(): void
    {
        $this->fakeContainer(['libc' => 'musl', 'libstdcxx' => 'no']);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A musl container without libstdc++ must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('missing_runtime_dependency', $e->type);
            $this->assertStringContainsString('does not add system libraries', $e->getMessage());
        }

        $this->assertSame([], $this->transfers());
        $this->assertSame([], $this->invocationsContaining("'docker' 'cp'"));
    }

    public function test_a_symlinked_installation_directory_is_refused_rather_than_followed(): void
    {
        $this->fakeContainer(['symlinks' => ['/opt/factory']]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A redirected installation path must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('unsafe_installation_path', $e->type);
            $this->assertStringContainsString('never follows a path', $e->getMessage());
        }

        $this->assertSame([], $this->transfers());
    }

    public function test_an_executable_path_that_is_a_symlink_is_refused(): void
    {
        $this->fakeContainer(['symlinks' => ['/opt/factory/bin/opencode']]);

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('it is a symbolic link');

        $this->installation()->install($this->prepared);
    }

    public function test_an_installation_path_outside_a_factory_runtime_directory_is_refused(): void
    {
        config()->set('factory.opencode.install_path', '/opencode');

        $this->expectException(OpenCodeException::class);
        $this->expectExceptionMessage('inside a Factory runtime directory');

        $this->installation()->install($this->prepared);
    }

    public function test_a_transfer_that_fails_is_reported_and_nothing_is_recorded(): void
    {
        $this->fakeContainer(['failures' => ['cp']]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A failed transfer must be reported.');
        } catch (WorkspaceException $e) {
            $this->assertSame('command_execution_failed', $e->type);
        }

        $this->assertFileDoesNotExist($this->workspace->path.'/opencode/installation.json');
    }

    public function test_an_opencode_process_left_running_after_verification_is_reported(): void
    {
        $this->fakeContainer(['service' => true]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A stray service must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stray_service', $e->type);
            $this->assertStringContainsString('no OpenCode daemon, server or background service', $e->getMessage());
        }
    }

    public function test_a_development_user_that_cannot_execute_it_is_reported(): void
    {
        $this->fakeContainer(['executable' => false]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An inexecutable runtime must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_execution_failed', $e->type);
            $this->assertStringContainsString('may not execute it', $e->getMessage());
        }
    }

    public function test_a_failed_process_probe_cannot_establish_that_no_runtime_is_running(): void
    {
        // A probe that did not succeed is "unknown", and unknown is not "no".
        $this->fakeContainer(['procfs' => false]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An unestablished runtime state must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
            $this->assertStringContainsString('never inferred from a probe that did not succeed', $e->getMessage());
        }
    }

    public function test_unexpected_probe_output_cannot_establish_that_no_runtime_is_running(): void
    {
        $this->fakeContainer(['serviceProbe' => Process::result("probe=ok\nrunning=perhaps\n")]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An unrecognised probe answer must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
        }
    }

    public function test_an_empty_probe_answer_cannot_establish_that_no_runtime_is_running(): void
    {
        $this->fakeContainer(['serviceProbe' => Process::result('')]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An empty probe answer must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
        }
    }

    public function test_an_unreadable_process_entry_cannot_establish_that_no_runtime_is_running(): void
    {
        // The probe enumerated the table but could not read part of it. An
        // unreadable entry is not an absent runtime.
        $this->fakeContainer(['serviceProbe' => Process::result(
            "probe=ok\nhidden=no\nseen=7\nunreadable=2\nself=yes\nrunning=no\n"
        )]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('An unreadable process table must not be reported as confirmed absence.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
            $this->assertStringContainsString('2 of the 7 process entries', $e->getMessage());
        }
    }

    public function test_a_process_table_that_hides_other_users_cannot_establish_that_no_runtime_is_running(): void
    {
        // Under hidepid, a runtime started by another user is not listed at
        // all, so there is not even an unreadable entry to count.
        $this->fakeContainer(['serviceProbe' => Process::result(
            "probe=ok\nhidden=yes\nseen=3\nunreadable=0\nself=yes\nrunning=no\n"
        )]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A process table that hides other users must not be reported as confirmed absence.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
            $this->assertStringContainsString('does not list the processes of other users', $e->getMessage());
        }
    }

    public function test_a_probe_that_cannot_see_its_own_process_establishes_nothing(): void
    {
        $this->fakeContainer(['serviceProbe' => Process::result(
            "probe=ok\nhidden=no\nseen=3\nunreadable=0\nself=no\nrunning=no\n"
        )]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A probe that cannot see itself must not be reported as confirmed absence.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
            $this->assertStringContainsString('its own process', $e->getMessage());
        }
    }

    public function test_a_probe_that_does_not_say_how_much_it_read_establishes_nothing(): void
    {
        // The answer the probe used to give, before it reported coverage.
        $this->fakeContainer(['serviceProbe' => Process::result("probe=ok\nrunning=no\n")]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A probe that reports no coverage must not be reported as confirmed absence.');
        } catch (OpenCodeException $e) {
            $this->assertSame('runtime_state_unknown', $e->type);
        }
    }

    public function test_a_sighting_is_reported_as_a_stray_service_even_when_part_of_the_table_was_unreadable(): void
    {
        // Finding a runtime is never uncertain: what the probe could not read
        // cannot unfind what it did.
        $this->fakeContainer(['serviceProbe' => Process::result(
            "probe=ok\nhidden=yes\nseen=7\nunreadable=2\nself=no\nrunning=yes\n"
        )]);

        try {
            $this->installation()->install($this->prepared);
            $this->fail('A stray service must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('stray_service', $e->type);
        }
    }

    public function test_an_ordinary_process_termination_race_is_not_uncertainty(): void
    {
        // Processes that exited between the listing and the read leave no
        // entry behind; only entries that are still there and still unreadable
        // are counted, so an ordinary race does not fail an installation.
        $this->fakeContainer(['serviceProbe' => Process::result(
            "probe=ok\nhidden=no\nseen=5\nunreadable=0\nself=yes\nrunning=no\n"
        )]);

        $runtime = $this->installation()->install($this->prepared);

        $this->assertContains('no OpenCode service is left running in the container', $runtime->verified);
    }

    /*
    |--------------------------------------------------------------------------
    | Artifact provenance
    |--------------------------------------------------------------------------
    |
    | A workspace pinned to an older version keeps it, deliberately. That is a
    | different statement from "the artifact it was installed from is still
    | approved", and the two are reconciled separately.
    |
    */

    public function test_the_installation_records_the_release_artifact_it_came_from(): void
    {
        $runtime = $this->installation()->install($this->prepared);

        $this->assertSame('opencode-linux-arm64.tar.gz', $runtime->asset);
        $this->assertSame(hash('sha256', $this->archive), $runtime->archiveSha256);
    }

    public function test_an_installation_from_an_artifact_that_is_no_longer_approved_is_reported(): void
    {
        $this->installation()->install($this->prepared);

        // The same version, a corrected digest: the executable in the
        // container was installed from something that is no longer approved.
        $this->approveRelease(['linux-arm64' => $this->releaseArchive('a-corrected-executable')]);

        try {
            $this->installation()->inspect($this->prepared);
            $this->fail('An installation from an unapproved artifact must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('installation_not_approved', $e->type);
            $this->assertStringContainsString('no longer the approved', $e->getMessage());
        }

        // Nothing was replaced, reinstalled or repaired.
        $this->assertSame(
            hash('sha256', 'the-executable'),
            $this->containerFileAt('/opt/factory/bin/opencode')['sha256'],
        );
    }

    public function test_an_installation_without_recorded_provenance_reports_the_limitation(): void
    {
        $this->installation()->install($this->prepared);

        $path = $this->workspace->path.'/opencode/installation.json';
        $manifest = json_decode((string) file_get_contents($path), true);
        unset($manifest['asset'], $manifest['archive_sha256']);
        file_put_contents($path, (string) json_encode($manifest));

        $this->containerTransfers = [];

        $runtime = $this->installation()->inspect($this->prepared);

        $this->assertNull($runtime->asset);
        $this->assertContains(
            'its release artifact is not recorded, so provenance against the current approval could not be '
                .'established — the installation predates artifact provenance and was left exactly as it is',
            $runtime->verified,
        );
        $this->assertSame([], $this->transfers());
    }

    public function test_a_pinned_older_version_is_not_reconciled_against_the_current_approval(): void
    {
        $this->installation()->install($this->prepared);

        $this->approveRelease(['linux-arm64' => $this->releaseArchive('a-newer-executable')], version: '2.8.0');

        $runtime = $this->installation()->inspect($this->prepared);

        $this->assertSame('2.7.0', $runtime->version);
        $this->assertContains(
            'it is pinned to OpenCode 2.7.0, so its artifact was not reconciled against the approval of 2.8.0',
            $runtime->verified,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Inspection
    |--------------------------------------------------------------------------
    */

    public function test_inspecting_an_environment_with_no_runtime_reports_none(): void
    {
        $this->assertNull($this->installation()->inspect($this->prepared));
        $this->assertSame([], $this->transfers());
        Http::assertNothingSent();
    }

    public function test_inspection_reports_the_installed_runtime_without_changing_anything(): void
    {
        $installed = $this->installation()->install($this->prepared);
        $this->containerTransfers = [];

        $runtime = $this->installation()->inspect($this->prepared);

        $this->assertNotNull($runtime);
        $this->assertSame($installed->executableSha256, $runtime->executableSha256);
        $this->assertSame($installed->installedAt, $runtime->installedAt);
        $this->assertTrue($runtime->reused);
        $this->assertSame([], $this->transfers());
    }

    public function test_inspection_never_downloads_installs_or_repairs(): void
    {
        $this->installation()->install($this->prepared);

        $recordedAt = filemtime($this->workspace->path.'/opencode/installation.json');
        $this->containerTransfers = [];
        Http::fake(['github.com/*' => fn () => throw new ConnectionException('nothing may be downloaded')]);

        $this->installation()->inspect($this->prepared);

        $this->assertSame([], $this->transfers());
        $this->assertSame($recordedAt, filemtime($this->workspace->path.'/opencode/installation.json'));

        foreach ($this->commandsAs('root') as $command) {
            $this->assertNotSame('mv', $command[0] ?? '');
        }
    }

    public function test_inspection_of_a_corrupted_installation_reports_it_without_repairing_it(): void
    {
        $this->installation()->install($this->prepared);
        $this->containerFile('/opt/factory/bin/opencode', 'tampered');

        try {
            $this->installation()->inspect($this->prepared);
            $this->fail('A corrupted runtime must be reported.');
        } catch (OpenCodeException $e) {
            $this->assertSame('executable_digest_mismatch', $e->type);
            $this->assertSame('verification', $e->phase);
        }

        $this->assertSame(hash('sha256', 'tampered'), $this->containerFileAt('/opt/factory/bin/opencode')['sha256']);
    }

    public function test_inspection_reports_a_pinned_older_version_rather_than_failing_on_it(): void
    {
        $this->installation()->install($this->prepared);

        $this->approveRelease(['linux-arm64' => $this->releaseArchive('a-newer-executable')], version: '2.8.0');

        $runtime = $this->installation()->inspect($this->prepared);

        $this->assertNotNull($runtime);
        $this->assertSame('2.7.0', $runtime->version);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function installation(): OpenCodeInstallation
    {
        return new OpenCodeInstallation(new OpenCodeDistribution, new DevContainers);
    }

    /** The prepared environment, with one field replaced. */
    private function preparedWith(
        ?string $remoteUser = null,
        ?string $containerId = null,
        ?array $idLabels = null,
    ): PreparedWorkspace {
        return new PreparedWorkspace(
            workspace: $this->prepared->workspace,
            containerId: $containerId ?? $this->prepared->containerId,
            containerWorkspaceFolder: $this->prepared->containerWorkspaceFolder,
            remoteUser: $remoteUser ?? $this->prepared->remoteUser,
            configPath: $this->prepared->configPath,
            idLabels: $idLabels ?? $this->prepared->idLabels,
            composeProject: $this->prepared->composeProject,
            readiness: $this->prepared->readiness,
        );
    }

    /** Every command that ran inside the container, as one string each. */
    private function containerCommandScripts(): array
    {
        return array_map(
            fn (array $invocation) => implode("\n", $invocation['command']),
            $this->containerCommands,
        );
    }

    /** The checkout's commit, branch and file listing, for comparison. */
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
