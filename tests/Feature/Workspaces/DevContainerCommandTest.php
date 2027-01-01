<?php

namespace Tests\Feature\Workspaces;

use App\Workspaces\CommandResult;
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
 * Running development commands inside a prepared environment.
 *
 * The distinction this whole suite exists for is between a command that
 * *failed* and a command that *reported failure*. A test run that finds broken
 * tests has done exactly what it was asked to; an unreachable Docker daemon has
 * not. One comes back as a result, the other as an exception, and nothing in
 * between retries anything.
 */
class DevContainerCommandTest extends TestCase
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

        $this->prepared = $this->manager()->provision($this->workspace);

        // Everything above is setup; only the commands a test runs itself are
        // of interest.
        $this->invocations = [];
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The invocation
    |--------------------------------------------------------------------------
    */

    public function test_a_command_runs_through_the_standard_interface_against_the_established_identity(): void
    {
        $this->answers['execute'] = fn () => Process::result('ok');

        $this->manager()->execute($this->prepared, ['php', 'artisan', 'migrate']);

        $arguments = $this->invocationContaining("'exec'")['arguments'];

        $this->assertSame(['devcontainer', 'exec'], array_slice($arguments, 0, 2));
        $this->assertSame($this->workspace->repositoryPath, $arguments[array_search('--workspace-folder', $arguments, true) + 1]);
        $this->assertSame([
            DevContainers::WORKSPACE_LABEL => $this->workspace->id,
            DevContainers::FOLDER_LABEL => $this->workspace->repositoryPath,
        ], $this->idLabelsOf($arguments));
        $this->assertSame(['php', 'artisan', 'migrate'], $this->commandAfterSeparator($arguments));
    }

    public function test_a_command_is_passed_as_arguments_and_never_interpolated_into_a_host_shell(): void
    {
        $this->answers['execute'] = fn () => Process::result('ok');

        $this->manager()->execute($this->prepared, ['echo', 'a; rm -rf /', '$(whoami)', '&& touch /tmp/pwned']);

        $arguments = $this->invocationContaining("'exec'")['arguments'];

        // Each dangerous-looking fragment survives intact as one argument,
        // which is precisely the point: no shell ever sees any of it.
        $this->assertSame(
            ['echo', 'a; rm -rf /', '$(whoami)', '&& touch /tmp/pwned'],
            $this->commandAfterSeparator($arguments),
        );
        $this->assertSame('devcontainer', $arguments[0]);
    }

    #[DataProvider('invalidCommands')]
    public function test_a_command_that_is_not_a_list_of_arguments_is_refused(array $command): void
    {
        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('non-empty list of non-empty arguments');

        $this->manager()->execute($this->prepared, $command);
    }

    public static function invalidCommands(): array
    {
        return [
            'nothing' => [[]],
            'an empty argument' => [['php', '']],
            'a keyed array' => [['command' => 'php']],
            'a sparse list' => [[1 => 'php']],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Results
    |--------------------------------------------------------------------------
    */

    public function test_standard_output_standard_error_and_the_exit_code_are_all_preserved(): void
    {
        $this->answers['execute'] = fn () => Process::result(
            output: "PASS  Tests\\Unit\\ExampleTest\n",
            errorOutput: "PHP Deprecated: something\n",
            exitCode: 0,
        );

        $result = $this->manager()->execute($this->prepared, ['php', 'artisan', 'test']);

        $this->assertInstanceOf(CommandResult::class, $result);
        $this->assertSame(['php', 'artisan', 'test'], $result->command);
        $this->assertSame(0, $result->exitCode);
        $this->assertTrue($result->successful());
        $this->assertStringContainsString('PASS', $result->output);
        $this->assertStringContainsString('Deprecated', $result->errorOutput);
    }

    public function test_an_expected_non_zero_exit_code_is_a_result_and_not_a_failure(): void
    {
        $this->answers['execute'] = fn () => Process::result(
            output: "FAILED  Tests\\Feature\\ThingTest\n1 failed",
            errorOutput: '',
            exitCode: 1,
        );

        $result = $this->manager()->execute($this->prepared, ['php', 'artisan', 'test']);

        $this->assertSame(1, $result->exitCode);
        $this->assertTrue($result->failed());
        $this->assertStringContainsString('1 failed', $result->output);
    }

    #[DataProvider('exitCodes')]
    public function test_every_exit_code_comes_back_unchanged(int $code): void
    {
        $this->answers['execute'] = fn () => Process::result(output: '', errorOutput: '', exitCode: $code);

        $this->assertSame($code, $this->manager()->execute($this->prepared, ['false'])->exitCode);
    }

    public static function exitCodes(): array
    {
        return [[0], [1], [2], [7], [42], [127], [137]];
    }

    public function test_a_failed_command_is_never_retried(): void
    {
        $this->answers['execute'] = fn () => Process::result(output: 'nope', errorOutput: '', exitCode: 3);

        $this->manager()->execute($this->prepared, ['php', 'artisan', 'test']);

        $this->assertCount(1, $this->invocationsContaining("'exec'"));
    }

    /*
    |--------------------------------------------------------------------------
    | Infrastructure failures
    |--------------------------------------------------------------------------
    */

    public function test_an_environment_that_is_gone_is_an_infrastructure_failure_not_a_result(): void
    {
        $this->answers['execute'] = fn () => Process::result(
            output: '',
            errorOutput: 'Error: Dev container not found.',
            exitCode: 1,
        );

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('This is an infrastructure failure, not a command result');

        $this->manager()->execute($this->prepared, ['php', '-v']);
    }

    public function test_an_unreachable_docker_daemon_is_an_infrastructure_failure(): void
    {
        $this->answers['execute'] = fn () => Process::result(
            output: '',
            errorOutput: 'Cannot connect to the Docker daemon at unix:///var/run/docker.sock.',
            exitCode: 1,
        );

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Docker daemon is not reachable');

        $this->manager()->execute($this->prepared, ['php', '-v']);
    }

    public function test_a_silent_failure_with_docker_not_answering_is_an_infrastructure_failure(): void
    {
        $this->answers['execute'] = fn () => Process::result(output: '', errorOutput: '', exitCode: 1);
        $this->answers['docker'] = fn (array $arguments) => ($arguments[1] ?? null) === 'version'
            ? Process::result(output: '', errorOutput: 'Cannot connect to the Docker daemon.', exitCode: 1)
            : null;

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Docker daemon is not reachable');

        $this->manager()->execute($this->prepared, ['git', 'diff', '--quiet']);
    }

    public function test_a_silent_failure_with_docker_answering_is_the_commands_own_result(): void
    {
        $this->answers['execute'] = fn () => Process::result(output: '', errorOutput: '', exitCode: 1);

        $this->assertSame(1, $this->manager()->execute($this->prepared, ['git', 'diff', '--quiet'])->exitCode);
    }

    public function test_a_command_that_overruns_its_timeout_is_reported_as_a_timeout(): void
    {
        config()->set('factory.devcontainer.command_timeout', 99);

        $this->answers['execute'] = fn () => throw $this->timedOut();

        try {
            $this->manager()->execute($this->prepared, ['php', 'artisan', 'test']);
            $this->fail('The command was expected to time out.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('did not finish within 99 seconds', $e->getMessage());
            $this->assertStringContainsString('FACTORY_DEVCONTAINER_COMMAND_TIMEOUT', $e->getMessage());
        }
    }

    public function test_a_caller_may_bound_one_command_more_tightly_than_the_default(): void
    {
        config()->set('factory.devcontainer.command_timeout', 900);

        $this->answers['execute'] = fn () => throw $this->timedOut();

        try {
            $this->manager()->execute($this->prepared, ['sleep', '600'], timeout: 5);
            $this->fail('The command was expected to time out.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('did not finish within 5 seconds', $e->getMessage());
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

    private function timedOut(): ProcessTimedOutException
    {
        $process = new SymfonyProcess(['true']);

        return new ProcessTimedOutException(
            new SymfonyTimeoutException($process, SymfonyTimeoutException::TYPE_GENERAL),
            new ProcessResult($process),
        );
    }
}
