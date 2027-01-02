<?php

namespace Tests\Feature\Doctor;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * php artisan factory:doctor — host readiness diagnostics.
 *
 * Every external command is faked, so the suite runs on a machine with no
 * Docker, no GitHub CLI and no Dev Container CLI, and stray processes are
 * prevented so an unfaked command fails the test instead of escaping to the
 * host.
 */
class FactoryDoctorTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = sys_get_temp_dir().'/factory-doctor-'.bin2hex(random_bytes(6));
        mkdir($this->workspace, 0o755, true);

        config()->set('factory.workspace.root', $this->workspace);

        Process::preventStrayProcesses();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->workspace)) {
            @chmod($this->workspace, 0o755);
            @rmdir($this->workspace);
        }

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The healthy host
    |--------------------------------------------------------------------------
    */

    public function test_a_fully_provisioned_host_passes_every_check(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('2.43.0')
            ->expectsOutputToContain('2.63.2')
            ->expectsOutputToContain('27.4.0')
            ->expectsOutputToContain('0.72.0')
            ->expectsOutputToContain($this->workspace)
            ->expectsOutputToContain('available')
            ->expectsOutputToContain('Basic host readiness confirmed')
            ->assertSuccessful();
    }

    public function test_the_checks_are_read_only(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')->assertSuccessful();

        Process::assertDidntRun(fn ($process) => (bool) preg_match(
            '/\b(push|commit|checkout|branch|clone|build|pull|run|up|start)\b/',
            $process->command,
        ));
    }

    public function test_every_external_command_is_bounded_by_the_configured_timeout(): void
    {
        config()->set('factory.doctor.timeout', 7);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')->assertSuccessful();

        Process::assertRan(fn ($process) => $process->timeout === 7);
    }

    /*
    |--------------------------------------------------------------------------
    | Host tools
    |--------------------------------------------------------------------------
    */

    #[DataProvider('hostTools')]
    public function test_a_missing_executable_fails_its_check_without_an_exception(
        string $command,
        string $label,
        string $software,
    ): void {
        Process::fake($this->healthyHost([
            $command => Process::result(output: '', errorOutput: 'sh: '.$command.': command not found', exitCode: 127),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain($label)
            ->expectsOutputToContain($software.' is not installed')
            ->assertFailed();
    }

    #[DataProvider('hostTools')]
    public function test_a_failing_command_fails_its_check(string $command, string $label, string $software): void
    {
        Process::fake($this->healthyHost([
            $command => Process::result(output: '', errorOutput: 'unusable', exitCode: 1),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain($label)
            // Installed but unusable is not the same diagnosis as missing.
            ->doesntExpectOutputToContain($software.' is not installed')
            ->assertFailed();
    }

    #[DataProvider('hostTools')]
    public function test_a_command_that_never_returns_is_reported_as_a_timeout(
        string $command,
        string $label,
        string $software,
    ): void {
        config()->set('factory.doctor.timeout', 10);

        Process::fake($this->healthyHost([
            $command => fn () => $this->timedOut($command),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain($label)
            ->doesntExpectOutputToContain($software.' is not installed')
            ->expectsOutputToContain('did not finish within 10 seconds')
            ->assertFailed();
    }

    public static function hostTools(): array
    {
        return [
            'git' => ['git --version', 'Git', 'Git'],
            'gh' => ['gh --version', 'GitHub CLI', 'The GitHub CLI (gh)'],
            'docker' => ['docker --version', 'Docker', 'Docker'],
            'compose' => ['docker compose version', 'Docker Compose', 'The Docker Compose plugin'],
            'devcontainer' => ['devcontainer --version', 'Dev Container CLI', 'The Dev Container CLI (devcontainer)'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Operational access
    |--------------------------------------------------------------------------
    */

    /**
     * The Factory authenticates per repository, so a host with no globally
     * authenticated GitHub CLI identity is a healthy host. The CLI must still
     * be installed: it is how the Factory talks to GitHub, with a credential
     * supplied per subprocess.
     */
    public function test_a_host_with_no_global_github_authentication_passes(): void
    {
        Process::fake($this->healthyHost([
            'gh auth status' => Process::result(
                output: '',
                errorOutput: 'You are not logged into any GitHub hosts.',
                exitCode: 1,
            ),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('2.63.2')
            ->expectsOutputToContain('Basic host readiness confirmed')
            ->assertSuccessful();

        // Not merely tolerated: never asked.
        Process::assertDidntRun(fn ($process) => str_contains((string) $process->command, 'auth'));
    }

    /**
     * The Doctor diagnoses a host, not a registry. It must not iterate the
     * registered repositories, make a network call on one's behalf, or read a
     * stored credential — a diagnostic command that decrypts tokens is a
     * diagnostic command that can leak them.
     */
    public function test_the_doctor_never_inspects_the_repository_registry(): void
    {
        Process::fake($this->healthyHost());
        Http::preventStrayRequests();

        $this->artisan('factory:doctor')->assertSuccessful();

        Process::assertDidntRun(fn ($process) => str_contains(
            is_array($process->command) ? implode(' ', $process->command) : (string) $process->command,
            'repos/',
        ));
    }

    public function test_an_inaccessible_docker_daemon_is_distinguished_from_a_missing_docker(): void
    {
        Process::fake($this->healthyHost([
            "docker version --format '{{.Server.Version}}'" => Process::result(
                output: '',
                errorOutput: 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock.',
                exitCode: 1,
            ),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('27.4.0')
            ->expectsOutputToContain('The Docker daemon is not reachable')
            ->assertFailed();
    }

    public function test_a_docker_socket_this_identity_may_not_use_is_reported_as_a_permission_problem(): void
    {
        Process::fake($this->healthyHost([
            "docker version --format '{{.Server.Version}}'" => Process::result(
                output: '',
                errorOutput: 'permission denied while trying to connect to the Docker daemon socket',
                exitCode: 1,
            ),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('may not use it')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace
    |--------------------------------------------------------------------------
    */

    public function test_a_missing_workspace_root_fails_and_is_not_created(): void
    {
        $missing = $this->workspace.'/not-provisioned';

        config()->set('factory.workspace.root', $missing);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('does not exist')
            ->assertFailed();

        $this->assertFalse(file_exists($missing), 'The Doctor must never create the workspace root.');
    }

    public function test_a_workspace_root_that_is_not_a_directory_fails(): void
    {
        $file = $this->workspace.'/a-file';
        touch($file);

        config()->set('factory.workspace.root', $file);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('is not a directory')
            ->assertFailed();

        unlink($file);
    }

    public function test_an_unwritable_workspace_root_fails(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('Root may write to any directory regardless of its mode.');
        }

        chmod($this->workspace, 0o500);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('is not writable by this identity')
            ->assertFailed();
    }

    public function test_available_capacity_is_reported_but_never_fails_the_run_on_its_own(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('available')
            ->expectsOutputToContain('INFO')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | The engineering runtime
    |--------------------------------------------------------------------------
    |
    | Configuration checks only. An engineering runtime that is not installed
    | anywhere must never fail a host's diagnostics, and the Doctor must never
    | be the thing that downloads a 268 MB executable.
    |
    */

    public function test_the_approved_opencode_release_and_its_artifacts_are_reported(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('OpenCode release')
            ->expectsOutputToContain('v2.7.0, 6 approved artifacts')
            ->assertSuccessful();
    }

    public function test_an_unapproved_opencode_version_fails_its_check(): void
    {
        config()->set('factory.opencode.version', '2.9.9');

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('No OpenCode release [2.9.9] is approved')
            ->assertFailed();
    }

    public function test_a_runtime_latest_selector_fails_its_check(): void
    {
        config()->set('factory.opencode.version', 'latest');

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('An exact version is required')
            ->assertFailed();
    }

    public function test_missing_artifact_integrity_information_fails_its_check(): void
    {
        config()->set('factory.opencode.releases', ['2.7.0' => [
            'linux-arm64' => ['asset' => 'opencode-linux-arm64.tar.gz'],
        ]]);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('never downloaded without the digest it must match')
            ->assertFailed();
    }

    public function test_an_artifact_location_outside_the_approved_sources_fails_its_check(): void
    {
        config()->set('factory.opencode.url', 'https://cdn.example.test/{version}/{asset}');

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('not one of the approved distribution sources')
            ->assertFailed();
    }

    public function test_an_unusable_artifact_cache_location_fails_its_check(): void
    {
        config()->set('factory.opencode.cache', 'storage/relative');

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('is not an absolute path')
            ->assertFailed();
    }

    public function test_an_unwritable_artifact_cache_fails_its_check(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('Root may write to any directory regardless of its mode.');
        }

        $cache = $this->workspace.'/artifacts';
        mkdir($cache, 0o700);
        chmod($cache, 0o500);

        config()->set('factory.opencode.cache', $cache);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('is not writable by this identity')
            ->assertFailed();

        chmod($cache, 0o700);
        rmdir($cache);
    }

    public function test_the_runtime_checks_download_and_install_nothing(): void
    {
        Http::fake();
        Process::fake($this->healthyHost());

        config()->set('factory.opencode.cache', $this->workspace.'/artifacts');

        $this->artisan('factory:doctor')->assertSuccessful();

        Http::assertNothingSent();
        Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'docker cp'));
        Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'docker exec'));

        // The cache is created by the first fetch, never by a diagnostic run.
        $this->assertDirectoryDoesNotExist($this->workspace.'/artifacts');
    }

    public function test_an_uninstalled_runtime_never_fails_a_hosts_diagnostics(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->doesntExpectOutputToContain('no OpenCode runtime')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | Engineering runtime configuration
    |--------------------------------------------------------------------------
    */

    public function test_the_native_configuration_is_reported_with_its_fingerprint(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('resources/opencode/opencode.json')
            ->expectsOutputToContain('1 provider, 3 agents, 12 policies')
            ->expectsOutputToContain('/etc/opencode/opencode.json')
            ->assertSuccessful();
    }

    public function test_a_missing_native_configuration_fails_its_check(): void
    {
        Process::fake($this->healthyHost());

        config()->set('factory.opencode.configuration.path', $this->workspace.'/absent.json');

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('No administrator-owned OpenCode configuration exists')
            ->assertFailed();
    }

    public function test_a_configuration_missing_a_mandatory_policy_fails_its_check(): void
    {
        Process::fake($this->healthyHost());

        $document = json_decode((string) file_get_contents(resource_path('opencode/opencode.json')), true);
        $document['policies'] = array_values(array_filter(
            $document['policies'],
            fn (array $rule) => $rule['action'] !== 'mcp.use',
        ));

        file_put_contents($path = $this->workspace.'/opencode.json', (string) json_encode($document));
        config()->set('factory.opencode.configuration.path', $path);

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('does not establish the Factory\'s mandatory restrictions')
            ->assertFailed();

        @unlink($path);
    }

    public function test_an_invalid_credential_mapping_fails_its_check(): void
    {
        Process::fake($this->healthyHost());

        config()->set('factory.opencode.credentials', ['OPENAI_API_KEY' => 'OPENAI_API_KEY']);

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('is not a dedicated engineering credential name')
            ->assertFailed();
    }

    public function test_an_unusable_runtime_configuration_path_fails_its_check(): void
    {
        Process::fake($this->healthyHost());

        config()->set('factory.opencode.configuration.state_path', 'opt/factory/state/opencode');

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('is not an absolute container path')
            ->assertFailed();
    }

    public function test_a_missing_optional_provider_credential_never_fails_the_run(): void
    {
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('FACTORY_ENGINEERING_DEEPSEEK_API_KEY absent')
            ->assertSuccessful();
    }

    public function test_a_present_credential_is_reported_by_presence_and_never_by_value(): void
    {
        Process::fake($this->healthyHost());

        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = 'synthetic-canary-doctor';

        try {
            $this->artisan('factory:doctor')
                ->expectsOutputToContain('FACTORY_ENGINEERING_DEEPSEEK_API_KEY present')
                ->doesntExpectOutputToContain('synthetic-canary-doctor')
                ->assertSuccessful();
        } finally {
            unset($_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY']);
        }
    }

    public function test_the_configuration_check_installs_nothing_and_starts_no_runtime(): void
    {
        Http::fake();
        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')->assertSuccessful();

        Http::assertNothingSent();
        Process::assertNotRan(fn ($process) => str_contains((string) $process->command, 'opencode'));
    }

    /*
    |--------------------------------------------------------------------------
    | Application dependencies
    |--------------------------------------------------------------------------
    */

    public function test_a_database_that_cannot_be_reached_fails_its_check(): void
    {
        config()->set('database.default', 'unreachable');
        config()->set('database.connections.unreachable', [
            'driver' => 'sqlite',
            'database' => '/nonexistent/directory/database.sqlite',
        ]);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('Database connectivity')
            ->expectsOutputToContain('could not be used')
            ->assertFailed();
    }

    public function test_a_queue_that_cannot_carry_an_internal_handover_fails_its_check(): void
    {
        config()->set('queue.default', 'sync');

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('Queue configuration')
            ->assertFailed();
    }

    public function test_a_timeout_chain_that_is_out_of_order_fails_its_check(): void
    {
        // A qualification attempt allowed to outlive the queue's retry-after,
        // which is the inversion the chain exists to rule out.
        config()->set(
            'factory.qualification.job_timeout',
            (int) config('queue.connections.database.retry_after') + 1,
        );

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('Qualification timeouts')
            ->expectsOutputToContain('out of order')
            ->assertFailed();
    }

    public function test_strategy_constraints_nothing_could_be_executed_under_fail_their_check(): void
    {
        config()->set('factory.strategy.overrides', ['FixBug' => ['maximum_invocations' => 'several']]);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('"maximum_invocations" is not a positive whole number')
            ->assertFailed();
    }

    /** @param  array<string, mixed>  $settings */
    #[DataProvider('featureDeliverySettings')]
    public function test_what_is_asked_of_features_is_checked_against_what_an_execution_may_do(array $settings, string $line, bool $healthy): void
    {
        config()->set($settings);

        Process::fake($this->healthyHost());

        $run = $this->artisan('factory:doctor')->expectsOutputToContain($line);
        $healthy ? $run->assertSuccessful() : $run->assertFailed();
    }

    public static function featureDeliverySettings(): array
    {
        $mode = 'factory.strategy.implement_feature.mode';

        return [
            'switched off' => [[], 'disabled, so its requests stop at "prepared"', true],
            'usable' => [[$mode => 'pull_request'], 'pull_request, with at most 1 corrections', true],
            'misspelt' => [[$mode => 'publish'], 'is not one of disabled, local, pull_request', false],
            'too few invocations' => [
                [$mode => 'pull_request', 'factory.strategy.limits.maximum_invocations' => 2], 'takes at least 3 invocations', false,
            ],
        ];
    }

    /**
     * The execution job has to be able to contain the operations it runs.
     *
     * Source acquisition and provisioning happen one after the other, so a job
     * timeout below their sum would kill a preparation partway through a
     * container build however generous each individual subprocess timeout is.
     */
    public function test_an_execution_timeout_that_cannot_contain_preparation_fails_its_check(): void
    {
        config()->set('factory.execution.job_timeout', (int) config('factory.devcontainer.provision_timeout'));

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('Execution timeouts')
            ->expectsOutputToContain('run one after the other')
            ->assertFailed();
    }

    public function test_a_retry_after_below_the_execution_timeout_fails_its_check(): void
    {
        config()->set('queue.connections.database.retry_after', (int) config('factory.execution.job_timeout'));

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('Execution timeouts')
            ->expectsOutputToContain('handed to a second worker')
            ->assertFailed();
    }

    /**
     * The whole point of diagnosing this ahead of time: finding an
     * incompatible execution timeout must not cost a clone, a container or a
     * consumed queue job.
     */
    public function test_the_execution_timeout_check_provisions_nothing_and_consumes_no_job(): void
    {
        config()->set('queue.connections.database.retry_after', 60);

        Process::fake($this->healthyHost());
        Queue::fake();

        $this->artisan('factory:doctor')->assertFailed();

        // No workspace was allocated under the root, and nothing was built,
        // run or dispatched to find the answer.
        $this->assertSame([], glob($this->workspace.'/*'));

        Queue::assertNothingPushed();

        Process::assertDidntRun(fn ($process) => (bool) preg_match(
            '/devcontainer (up|exec)|docker (run|build)|queue:work/',
            (string) $process->command,
        ));
    }

    public function test_a_missing_ai_provider_key_fails_its_check(): void
    {
        config()->set('ai.providers.openai.key', null);

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('No API key is configured for AI provider [openai]')
            ->assertFailed();
    }

    public function test_an_unknown_ai_provider_fails_its_check(): void
    {
        config()->set('factory.qualification.provider', 'nowhere');

        Process::fake($this->healthyHost());

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('not defined in "ai.providers"')
            ->assertFailed();
    }

    public function test_the_ai_provider_check_makes_no_live_call(): void
    {
        Process::fake($this->healthyHost());
        Http::preventStrayRequests();

        $this->artisan('factory:doctor')->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | Continuation, exit codes and disclosure
    |--------------------------------------------------------------------------
    */

    public function test_diagnostics_continue_after_an_individual_failure(): void
    {
        config()->set('ai.providers.openai.key', null);

        Process::fake($this->healthyHost([
            'git --version' => Process::result(output: '', errorOutput: 'sh: git: command not found', exitCode: 127),
            "docker version --format '{{.Server.Version}}'" => Process::result(
                output: '',
                errorOutput: 'Cannot connect to the Docker daemon.',
                exitCode: 1,
            ),
        ]));

        $this->artisan('factory:doctor')
            // The first failure.
            ->expectsOutputToContain('Git is not installed')
            // A later external check still ran.
            ->expectsOutputToContain('The Docker daemon is not reachable')
            // So did the checks after every external one.
            ->expectsOutputToContain('Database connectivity')
            ->expectsOutputToContain('No API key is configured')
            ->assertFailed();

        Process::assertRan('devcontainer --version');
    }

    public function test_the_exit_code_is_zero_only_when_every_mandatory_check_passes(): void
    {
        Process::fake($this->healthyHost());
        $this->assertSame(0, $this->artisan('factory:doctor')->run());

        Process::fake($this->healthyHost([
            'docker --version' => Process::result(output: '', errorOutput: 'sh: docker: command not found', exitCode: 127),
        ]));
        $this->assertSame(1, $this->artisan('factory:doctor')->run());
    }

    /**
     * Diagnostic output is the kind of thing an operator pastes into a ticket,
     * so nothing a tool prints alongside its answer may travel with it.
     */
    public function test_credentials_in_command_output_are_never_printed(): void
    {
        Process::fake($this->healthyHost([
            'gh --version' => Process::result(
                "gh version 2.63.2 (2024-12-05)\n  Token: gho_sUpErSeCrEtToKeNvAlUe123\n"
            ),
            'git --version' => Process::result('git version 2.43.0 (built from ghp_anotherSecretValue456)'),
        ]));

        $this->artisan('factory:doctor')
            ->expectsOutputToContain('2.63.2')
            ->expectsOutputToContain('2.43.0')
            ->doesntExpectOutputToContain('gho_sUpErSeCrEtToKeNvAlUe123')
            ->doesntExpectOutputToContain('ghp_anotherSecretValue456')
            ->doesntExpectOutputToContain('Token')
            ->assertSuccessful();
    }

    public function test_a_failed_command_never_echoes_what_it_printed(): void
    {
        Process::fake($this->healthyHost([
            "docker version --format '{{.Server.Version}}'" => Process::result(
                output: '',
                errorOutput: 'error during connect: Head "http://docker/_ping": registry-token=sEcReT-xyz',
                exitCode: 1,
            ),
        ]));

        $this->artisan('factory:doctor')
            ->doesntExpectOutputToContain('sEcReT-xyz')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * A host where every tool is installed, authenticated and reachable.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function healthyHost(array $overrides = []): array
    {
        return array_merge([
            'git --version' => Process::result('git version 2.43.0'),
            'gh --version' => Process::result("gh version 2.63.2 (2024-12-05)\n"),
            'docker --version' => Process::result('Docker version 27.4.0, build bde2b89'),
            'docker compose version' => Process::result('Docker Compose version v2.31.0'),
            'devcontainer --version' => Process::result('0.72.0'),
            "docker version --format '{{.Server.Version}}'" => Process::result("27.4.0\n"),
        ], $overrides);
    }

    /** The exception Laravel raises when a process exceeds its timeout. */
    private function timedOut(string $command): ProcessTimedOutException
    {
        $process = new SymfonyProcess(['true']);

        return new ProcessTimedOutException(
            new SymfonyTimeoutException($process, SymfonyTimeoutException::TYPE_GENERAL),
            new ProcessResult($process),
        );
    }
}
