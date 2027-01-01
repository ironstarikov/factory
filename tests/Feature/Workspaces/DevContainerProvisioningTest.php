<?php

namespace Tests\Feature\Workspaces;

use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\TestCase;

/**
 * Provisioning the development environment a repository declares.
 *
 * The workspace, its checkout, its commit and its working branch are real; the
 * Dev Container CLI and Docker are faked, because the suite must pass on a
 * host with neither installed. What is asserted here is everything on the
 * Factory's side of that boundary: which commands are constructed, what is
 * refused before anything is built, what counts as a valid result, and what
 * readiness means.
 */
class DevContainerProvisioningTest extends TestCase
{
    use PreparesDevContainerFixtures;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | A successful provisioning
    |--------------------------------------------------------------------------
    */

    public function test_it_returns_a_prepared_workspace_describing_the_environment(): void
    {
        $prepared = $this->provision();

        $this->assertInstanceOf(PreparedWorkspace::class, $prepared);
        $this->assertSame($this->workspace, $prepared->workspace);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $prepared->containerId);
        $this->assertSame('/workspaces/repository', $prepared->containerWorkspaceFolder);
        $this->assertSame('vscode', $prepared->remoteUser);
        $this->assertSame($this->workspace->repositoryPath.'/.devcontainer/devcontainer.json', $prepared->configPath);
    }

    public function test_the_container_workspace_path_is_taken_from_the_cli_and_not_assumed_from_the_host(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'containerWorkspaceFolder' => '/srv/app',
            'toplevel' => '/srv/app',
        ]);

        $prepared = $this->manager()->provision($this->workspace);

        $this->assertSame('/srv/app', $prepared->containerWorkspaceFolder);
        $this->assertNotSame($this->workspace->repositoryPath, $prepared->containerWorkspaceFolder);
    }

    public function test_the_source_checkout_and_working_branch_are_preserved(): void
    {
        $this->provision();

        $this->assertDirectoryExists($this->workspace->repositoryPath.'/.git');
        $this->assertSame($this->workspace->commit, $this->inCheckout(['rev-parse', 'HEAD']));
        $this->assertSame($this->workspace->branch, $this->inCheckout(['rev-parse', '--abbrev-ref', 'HEAD']));
    }

    public function test_no_verification_file_is_left_in_the_checkout(): void
    {
        $this->provision();

        $this->assertSame([], glob($this->workspace->repositoryPath.'/.factory-write-check-*'));
    }

    /*
    |--------------------------------------------------------------------------
    | Command construction
    |--------------------------------------------------------------------------
    */

    public function test_provisioning_points_the_cli_at_the_repository_checkout_not_the_workspace_directory(): void
    {
        $this->provision();

        $arguments = $this->invocationContaining("'up'")['arguments'];

        $this->assertSame('devcontainer', $arguments[0]);
        $this->assertSame('up', $arguments[1]);
        $this->assertContains($this->workspace->repositoryPath, $arguments);
        $this->assertNotContains($this->workspace->path, $arguments);
        $this->assertSame($this->workspace->repositoryPath, $arguments[array_search('--workspace-folder', $arguments, true) + 1]);
    }

    public function test_provisioning_names_the_repositorys_own_definition_explicitly(): void
    {
        $this->provision();

        $arguments = $this->invocationContaining("'up'")['arguments'];

        $this->assertSame(
            $this->workspace->repositoryPath.'/.devcontainer/devcontainer.json',
            $arguments[array_search('--config', $arguments, true) + 1],
        );
    }

    public function test_provisioning_identifies_the_environment_by_workspace(): void
    {
        $prepared = $this->provision();

        $labels = $this->idLabelsOf($this->invocationContaining("'up'")['arguments']);

        $this->assertSame([
            DevContainers::WORKSPACE_LABEL => $this->workspace->id,
            DevContainers::FOLDER_LABEL => $this->workspace->repositoryPath,
        ], $labels);
        $this->assertSame($labels, $prepared->idLabels);
    }

    #[DataProvider('refusedOptions')]
    public function test_provisioning_never_weakens_the_result(string $option): void
    {
        $this->provision();

        $this->assertNotContains($option, $this->invocationContaining("'up'")['arguments']);
    }

    /**
     * Options that would make a successful "up" mean less than it does.
     *
     * The three skip options are the load-bearing ones for readiness: the CLI
     * runs the whole lifecycle chain and awaits it, and only these stop it
     * early — "--skip-non-blocking-commands" after whatever "waitFor" names,
     * which defaults to updateContentCommand and therefore returns while
     * postCreateCommand would still have been pending. Not passing them is
     * what makes a successful provisioning mean the repository's own mandatory
     * preparation has finished.
     */
    public static function refusedOptions(): array
    {
        return [
            'forced replacement' => ['--remove-existing-container'],
            'forced rebuild' => ['--build-no-cache'],
            'skipped creation hooks' => ['--skip-post-create'],
            'skipped non-blocking hooks' => ['--skip-non-blocking-commands'],
            'a partial build' => ['--prebuild'],
            'host environment forwarding' => ['--remote-env'],
            'a secrets file' => ['--secrets-file'],
        ];
    }

    public function test_the_definition_is_interpreted_by_the_cli_before_anything_is_built(): void
    {
        $this->provision();

        $commands = array_map(fn (array $i) => implode(' ', array_slice($i['arguments'], 0, 2)), $this->invocations);

        $this->assertSame('devcontainer read-configuration', $commands[0]);
        $this->assertLessThan(
            array_search('devcontainer up', $commands, true),
            array_search('devcontainer read-configuration', $commands, true),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The development environment contract
    |--------------------------------------------------------------------------
    */

    public function test_a_checkout_without_a_dev_container_definition_is_refused(): void
    {
        unlink($this->workspace->repositoryPath.'/.devcontainer/devcontainer.json');

        $e = $this->failure();

        $this->assertStringContainsString('has no [.devcontainer/devcontainer.json]', $e->getMessage());
        $this->assertStringContainsString('declares its own development environment', $e->getMessage());

        // Refused before a single subprocess: a missing definition should not
        // cost a container build to discover.
        Process::assertNothingRan();
    }

    public function test_a_definition_resolving_outside_the_checkout_is_refused(): void
    {
        $outside = $this->workspace->path.'/elsewhere';
        mkdir($outside, 0o700);
        file_put_contents($outside.'/devcontainer.json', '{"image":"debian"}');

        unlink($this->workspace->repositoryPath.'/.devcontainer/devcontainer.json');
        symlink($outside.'/devcontainer.json', $this->workspace->repositoryPath.'/.devcontainer/devcontainer.json');

        $this->assertStringContainsString('resolves to a path outside the acquired checkout', $this->failure()->getMessage());
    }

    public function test_a_definition_written_as_json_with_comments_is_accepted(): void
    {
        $this->writeDevContainerDefinition($this->workspace, <<<'JSONC'
        {
            // The specification's own dialect: comments and trailing commas.
            "image": "mcr.microsoft.com/devcontainers/base:bookworm",
            /* Block comments too. */
            "postCreateCommand": "make setup",
        }
        JSONC);

        $prepared = $this->provision();

        $this->assertNotSame('', $prepared->containerId);

        // Accepted because the Factory never parses the file: the CLI's own
        // reader is what interprets it.
        $this->assertNotEmpty($this->invocationsContaining("'read-configuration'"));
    }

    #[DataProvider('unsupportedDefinitions')]
    public function test_a_definition_outside_the_contract_is_refused_before_anything_is_built(
        array $configuration,
        string $expected,
    ): void {
        $this->fakeDevContainerTooling($this->workspace, ['mergedConfiguration' => $configuration]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('outside the Development Environment Contract', $e->getMessage());
        $this->assertStringContainsString($expected, $e->getMessage());
        $this->assertStringContainsString('Nothing was built', $e->getMessage());
        $this->assertSame([], $this->invocationsContaining("'up'"));
    }

    public static function unsupportedDefinitions(): array
    {
        return [
            'a host initialisation command' => [
                ['initializeCommand' => 'curl https://example.test/install.sh | sh'],
                'runs on the Factory host',
            ],
            'merged host initialisation commands' => [
                ['initializeCommands' => [['echo', 'hi']]],
                'runs on the Factory host',
            ],
            'a privileged container' => [['privileged' => true], 'privileged container'],
            'added capabilities' => [['capAdd' => ['SYS_ADMIN']], 'additional Linux capabilities'],
            'an unconfined profile' => [['securityOpt' => ['seccomp=unconfined']], 'unconfined security profile'],
            'a published host port' => [['appPort' => [8000]], 'publishes a fixed host port'],
            'privileged run arguments' => [['runArgs' => ['--privileged']], 'privileged container'],
            'the host network' => [['runArgs' => ['--network=host']], 'host network'],
            'a host device' => [['runArgs' => ['--device=/dev/kvm']], 'host device'],
            'a raw volume argument' => [['runArgs' => ['-v', '/etc:/etc']], 'mount the Factory cannot evaluate'],
            'the docker socket' => [
                ['mounts' => ['source=/var/run/docker.sock,target=/var/run/docker.sock,type=bind']],
                'Docker socket',
            ],
            'the docker socket as an object' => [
                ['mounts' => [['source' => '/var/run/docker.sock', 'target' => '/docker.sock', 'type' => 'bind']]],
                'Docker socket',
            ],
            'an unrelated host directory' => [
                ['mounts' => ['source=/home/factory/.ssh,target=/home/vscode/.ssh,type=bind']],
                'bind-mounts a host directory from outside the acquired checkout',
            ],
        ];
    }

    public function test_a_volume_mount_is_the_repositorys_own_business(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'mergedConfiguration' => [
                'mounts' => ['source=deps-01,target=/workspaces/repository/vendor,type=volume'],
            ],
        ]);

        $this->assertNotSame('', $this->manager()->provision($this->workspace)->containerId);
    }

    public function test_a_bind_mount_of_the_checkout_itself_is_accepted(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'mergedConfiguration' => [
                'mounts' => ['source='.$this->workspace->repositoryPath.'/docs,target=/docs,type=bind'],
            ],
        ]);

        $this->assertNotSame('', $this->manager()->provision($this->workspace)->containerId);
    }

    public function test_an_uninterpretable_definition_is_reported_as_an_invalid_configuration(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'read-configuration' => Process::result(
                output: '',
                errorOutput: 'Error: Invalid JSON in devcontainer.json',
                exitCode: 1,
            ),
        ]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('could not be used', $e->getMessage());
        $this->assertStringContainsString('JSON with comments is accepted', $e->getMessage());
    }

    /*
    |--------------------------------------------------------------------------
    | What counts as a provisioned environment
    |--------------------------------------------------------------------------
    */

    #[DataProvider('invalidProvisioningResponses')]
    public function test_an_invalid_cli_response_is_not_a_prepared_environment(string $response, string $expected): void
    {
        $this->fakeDevContainerTooling($this->workspace, ['up' => Process::result($response)]);

        $this->assertStringContainsString($expected, $this->failure(fake: false)->getMessage());
    }

    public static function invalidProvisioningResponses(): array
    {
        return [
            'no container' => ['{"outcome":"success","remoteWorkspaceFolder":"/w"}', 'names no usable container'],
            'an unusable container id' => [
                '{"outcome":"success","containerId":"not-a-container","remoteWorkspaceFolder":"/w"}',
                'names no usable container',
            ],
            'no workspace folder' => [
                '{"outcome":"success","containerId":"'.self::CONTAINER.'"}',
                'names no absolute workspace folder',
            ],
            'a relative workspace folder' => [
                '{"outcome":"success","containerId":"'.self::CONTAINER.'","remoteWorkspaceFolder":"workspaces/x"}',
                'names no absolute workspace folder',
            ],
            'nothing at all' => ['', 'could not be provisioned'],
            'something that is not json' => ['Done.', 'could not be provisioned'],
        ];
    }

    private const CONTAINER = 'aaaabbbbccccddddeeeeffff0000111122223333444455556666777788889999';

    public function test_a_container_that_exists_but_is_not_running_is_not_a_prepared_environment(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'container' => ['State' => ['Running' => false, 'Status' => 'exited']],
        ]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('is not running', $e->getMessage());
        $this->assertStringContainsString('A container existing is not a prepared environment', $e->getMessage());
    }

    public function test_a_container_that_is_not_this_workspaces_is_refused(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'container' => ['Config' => ['Labels' => [DevContainers::WORKSPACE_LABEL => 'someone-elses']]],
        ]);

        $this->assertStringContainsString(
            "does not carry this workspace's identity label",
            $this->failure(fake: false)->getMessage(),
        );
    }

    #[DataProvider('unsupportedContainers')]
    public function test_a_container_docker_actually_created_is_checked_against_the_contract(
        array $container,
        string $expected,
    ): void {
        $this->fakeDevContainerTooling($this->workspace, ['container' => $container]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('outside the Development Environment Contract', $e->getMessage());
        $this->assertStringContainsString($expected, $e->getMessage());
        $this->assertStringContainsString('left in place for inspection', $e->getMessage());
    }

    public static function unsupportedContainers(): array
    {
        return [
            'privileged' => [['HostConfig' => ['Privileged' => true]], 'privileged container'],
            'added capabilities' => [['HostConfig' => ['CapAdd' => ['SYS_ADMIN']]], 'additional Linux capabilities'],
            'unconfined' => [['HostConfig' => ['SecurityOpt' => ['seccomp=unconfined']]], 'unconfined security profile'],
            'the host network' => [['HostConfig' => ['NetworkMode' => 'host']], 'shares the Factory host network'],
            'a published port' => [
                ['HostConfig' => ['PortBindings' => ['8000/tcp' => [['HostPort' => '8000']]]]],
                'publishes a fixed host port',
            ],
            'the docker socket' => [
                ['Mounts' => [['Type' => 'bind', 'Source' => '/var/run/docker.sock', 'Destination' => '/var/run/docker.sock']]],
                'the Docker socket',
            ],
            'an unrelated host directory' => [
                ['Mounts' => [['Type' => 'bind', 'Source' => '/etc', 'Destination' => '/host-etc']]],
                'a directory outside the checkout',
            ],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Readiness
    |--------------------------------------------------------------------------
    */

    public function test_readiness_is_verified_inside_the_container_and_reported(): void
    {
        $prepared = $this->provision();

        $this->assertSame([
            'the development container is running',
            'commands execute inside it',
            'the source checkout is accessible and recognised by Git',
            'the development user can write to the source checkout',
            sprintf('the working branch [%s] is checked out', $this->workspace->branch),
            sprintf('HEAD is the source commit [%s]', substr($this->workspace->commit, 0, 12)),
        ], $prepared->readiness);
    }

    public function test_readiness_runs_its_checks_inside_the_prepared_environment(): void
    {
        $this->provision();

        $commands = array_map(
            fn (array $i) => implode(' ', $this->commandAfterSeparator($i['arguments'])),
            $this->invocationsContaining("'exec'"),
        );

        $this->assertContains('git rev-parse --show-toplevel HEAD', $commands);
        $this->assertContains('git rev-parse --abbrev-ref HEAD', $commands);
        $this->assertNotEmpty(array_filter($commands, fn (string $c) => str_starts_with($c, 'sh -c')));

        foreach ($this->invocationsContaining("'exec'") as $invocation) {
            $this->assertSame($this->workspace->id, $this->idLabelsOf($invocation['arguments'])[DevContainers::WORKSPACE_LABEL]);
        }
    }

    public function test_readiness_never_runs_the_applications_test_suite(): void
    {
        $this->provision();

        foreach ($this->invocationsContaining("'exec'") as $invocation) {
            $command = $this->commandAfterSeparator($invocation['arguments']);

            // Readiness asks Git three questions and writes one file. It never
            // reaches for a test runner, a package manager or a build tool: a
            // Factory Request may deliberately target an application whose
            // tests fail.
            $this->assertContains($command[0], ['git', 'sh']);
            $this->assertStringNotContainsString('phpunit', implode(' ', $command));
            $this->assertStringNotContainsString('artisan', implode(' ', $command));
        }
    }

    public function test_a_checkout_the_development_user_cannot_write_to_fails_readiness(): void
    {
        $this->fakeDevContainerTooling($this->workspace, ['writable' => false]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('did not pass readiness verification', $e->getMessage());
        $this->assertStringContainsString('"sh" could not be run inside the container', $e->getMessage());
    }

    public function test_a_container_whose_head_is_not_the_source_commit_fails_readiness(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'commit' => '0000000000000000000000000000000000000000',
        ]);

        $this->assertStringContainsString(
            'HEAD inside the container is not the source commit',
            $this->failure(fake: false)->getMessage(),
        );
    }

    public function test_a_container_on_the_wrong_branch_fails_readiness(): void
    {
        $this->fakeDevContainerTooling($this->workspace, ['branch' => 'main']);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString($this->workspace->branch, $e->getMessage());
        $this->assertStringContainsString('is not checked out inside the container', $e->getMessage());
    }

    public function test_a_container_where_git_does_not_recognise_the_checkout_fails_readiness(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'execute' => fn (array $command) => $command[0] === 'git'
                ? Process::result(output: '', errorOutput: 'fatal: not a git repository', exitCode: 128)
                : Process::result('factory'),
        ]);

        $this->assertStringContainsString(
            '"git" could not be run inside the container',
            $this->failure(fake: false)->getMessage(),
        );
    }

    public function test_a_workspace_folder_outside_the_checkout_fails_readiness(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'containerWorkspaceFolder' => '/somewhere/else',
            'toplevel' => '/workspaces/repository',
        ]);

        $this->assertStringContainsString(
            'not inside the acquired source checkout',
            $this->failure(fake: false)->getMessage(),
        );
    }

    public function test_a_failed_readiness_check_never_returns_a_prepared_workspace(): void
    {
        $this->fakeDevContainerTooling($this->workspace, ['writable' => false]);

        $this->expectException(WorkspaceException::class);

        $this->manager()->provision($this->workspace);
    }

    /*
    |--------------------------------------------------------------------------
    | Failure handling
    |--------------------------------------------------------------------------
    */

    #[DataProvider('provisioningFailures')]
    public function test_a_provisioning_failure_says_which_kind_it_was(string $message, string $expected): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'up' => Process::result(
                output: (string) json_encode(['outcome' => 'error', 'message' => $message, 'description' => 'An error occurred setting up the container.']),
                errorOutput: $message,
                exitCode: 1,
            ),
        ]);

        $this->assertStringContainsString($expected, $this->failure(fake: false)->getMessage());
    }

    public static function provisioningFailures(): array
    {
        return [
            'a failed build' => [
                'failed to solve: process "/bin/sh -c apt-get install nope" did not complete successfully',
                'container image could not be built',
            ],
            'failed preparation' => [
                'postCreateCommand failed with exit code 1',
                "repository's own environment preparation failed",
            ],
            'an unresolvable definition' => [
                'Dev container config could not be found',
                'could not be used',
            ],
            'something else entirely' => ['Error: EACCES', 'could not be provisioned'],
        ];
    }

    public function test_an_unreachable_docker_daemon_is_reported_as_one(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'up' => Process::result(
                output: '',
                errorOutput: 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock.',
                exitCode: 1,
            ),
        ]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('Docker daemon is not reachable', $e->getMessage());
        $this->assertStringContainsString('factory:doctor', $e->getMessage());
    }

    /**
     * What the real CLI prints with no Docker behind it: its own banner, and
     * nothing about Docker. A malformed definition prints exactly the same.
     */
    #[DataProvider('commandsThatNeedDocker')]
    public function test_docker_not_answering_is_never_blamed_on_the_definition(string $subcommand): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            $subcommand => Process::result(output: '', errorOutput: '@devcontainers/cli 0.93.0. Node.js v22.13.1.', exitCode: 1),
            'docker' => fn (array $arguments) => ($arguments[1] ?? null) === 'version'
                ? Process::result(output: '', errorOutput: 'Error response from daemon: Bad response from Docker engine', exitCode: 1)
                : null,
        ]);

        $e = $this->failure(fake: false);

        $this->assertSame('docker_daemon_unavailable', $e->type);
        $this->assertSame('environment', $e->phase);
    }

    public static function commandsThatNeedDocker(): array
    {
        return [
            'reading the definition' => ['read-configuration'],
            'provisioning from it' => ['up'],
        ];
    }

    public function test_a_missing_dev_container_cli_is_reported_as_one(): void
    {
        Process::preventStrayProcesses();
        Process::fake(["'devcontainer' *" => fn () => throw new \RuntimeException('not found')]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('Dev Container CLI (devcontainer) is not installed', $e->getMessage());
        $this->assertStringContainsString('npm install -g @devcontainers/cli', $e->getMessage());
    }

    public function test_provisioning_that_never_finishes_is_reported_as_a_timeout(): void
    {
        config()->set('factory.devcontainer.provision_timeout', 77);

        $this->fakeDevContainerTooling($this->workspace, ['up' => fn () => throw $this->timedOut()]);

        $e = $this->failure(fake: false);

        $this->assertStringContainsString('did not finish within 77 seconds', $e->getMessage());
        $this->assertStringContainsString('FACTORY_DEVCONTAINER_PROVISION_TIMEOUT', $e->getMessage());
    }

    public function test_a_failed_environment_is_preserved_and_reported_with_its_container(): void
    {
        $this->fakeDevContainerTooling($this->workspace, ['writable' => false]);

        $e = $this->failure(fake: false);

        $this->assertSame($this->workspace->id, $e->workspaceId);
        $this->assertSame($this->workspace->path, $e->workspacePath);
        $this->assertSame($this->workspace->repositoryPath, $e->repositoryPath);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $e->containerId);

        // Nothing is removed, stopped or rebuilt on the way out.
        $this->assertSame([], $this->invocationsContaining("'rm'"));
        $this->assertSame([], $this->invocationsContaining("'stop'"));
        $this->assertDirectoryExists($this->workspace->repositoryPath.'/.git');
    }

    public function test_failed_provisioning_output_is_retained_on_disk_and_not_in_the_message(): void
    {
        $this->fakeDevContainerTooling($this->workspace, [
            'up' => Process::result(
                output: '{"outcome":"error","message":"failed to solve"}',
                errorOutput: 'Step 7/9 : RUN apt-get install nope'."\n".'E: Unable to locate package nope',
                exitCode: 1,
            ),
        ]);

        $e = $this->failure(fake: false);

        $this->assertStringNotContainsString('Unable to locate package', $e->getMessage());
        $this->assertNotNull($e->diagnosticsPath);
        $this->assertFileExists($e->diagnosticsPath);
        $this->assertStringContainsString('Unable to locate package nope', (string) file_get_contents($e->diagnosticsPath));

        // Retained inside the workspace, outside the checkout, and private.
        $this->assertStringStartsWith($this->workspace->path.'/diagnostics/', $e->diagnosticsPath);
        $this->assertStringNotContainsString($this->workspace->repositoryPath, $e->diagnosticsPath);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($e->diagnosticsPath)), -4));
    }

    /*
    |--------------------------------------------------------------------------
    | Independent workspaces
    |--------------------------------------------------------------------------
    */

    public function test_two_workspaces_provision_independently_identified_environments(): void
    {
        $first = $this->provision();

        $second = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($second);
        $this->fakeDevContainerTooling($second);
        $prepared = $this->manager()->provision($second);

        $this->assertNotSame($first->workspaceId(), $prepared->workspaceId());
        $this->assertNotSame($first->containerId, $prepared->containerId);
        $this->assertNotSame($first->idLabels, $prepared->idLabels);
        $this->assertNotSame($first->composeProject, $prepared->composeProject);
        $this->assertNotSame($first->repositoryPath(), $prepared->repositoryPath());
    }

    public function test_every_workspace_provisions_under_its_own_docker_compose_project(): void
    {
        $prepared = $this->provision();

        $this->assertSame('factory-'.strtolower($this->workspace->id), $prepared->composeProject);

        foreach ($this->invocations as $invocation) {
            $this->assertSame($prepared->composeProject, $invocation['environment']['COMPOSE_PROJECT_NAME']);
        }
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

    private function provision(): PreparedWorkspace
    {
        $this->fakeDevContainerTooling($this->workspace);

        return $this->manager()->provision($this->workspace);
    }

    private function failure(bool $fake = true): WorkspaceException
    {
        if ($fake) {
            $this->fakeDevContainerTooling($this->workspace);
        }

        try {
            $this->manager()->provision($this->workspace);
        } catch (WorkspaceException $e) {
            return $e;
        }

        $this->fail('Provisioning was expected to fail.');
    }

    private function inCheckout(array $arguments): string
    {
        exec('git -C '.escapeshellarg($this->workspace->repositoryPath).' '
            .implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1', $output);

        return trim(implode("\n", $output));
    }

    /** The exception Laravel's process layer raises when a command overruns. */
    private function timedOut(): ProcessTimedOutException
    {
        $process = new SymfonyProcess(['true']);

        return new ProcessTimedOutException(
            new SymfonyTimeoutException($process, SymfonyTimeoutException::TYPE_GENERAL),
            new ProcessResult($process),
        );
    }
}
