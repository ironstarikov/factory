<?php

namespace Tests\Concerns;

use App\Workspaces\DevContainers;
use App\Workspaces\Workspace;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A real workspace on disk, and a fake Dev Container CLI and Docker in front
 * of it.
 *
 * Provisioning a development environment means building and running a
 * container, so these tests cannot run the real tooling: the suite must pass
 * with no Docker, no Dev Container CLI, no network and no GitHub access.
 * What *is* real is everything on the Factory's side of the boundary — the
 * workspace directory, the Git checkout, its commit and its working branch —
 * because the assertions about readiness, path handling and workspace
 * identity are only worth making against a real checkout.
 *
 * The fake answers the way the real tools do, with the shapes taken from
 * recorded output of "devcontainer up", "devcontainer exec" and
 * "docker inspect": a single JSON result line on standard output for the CLI,
 * the command's own output for exec, and Docker's container description for
 * inspect. Every invocation is recorded, which is what makes command
 * construction and credential isolation assertable.
 */
trait PreparesDevContainerFixtures
{
    /** Stands in for the sysadmin-provisioned workspace root. */
    private string $devContainerRoot;

    /** Every faked invocation: its command line, its arguments and its environment. */
    private array $invocations = [];

    /** Containers the faked "devcontainer up" has created, by ID. */
    private array $containers = [];

    /**
     * Volumes the faked Docker daemon holds, by name.
     *
     * Each records whether it is anonymous and which container mounts it,
     * because that is the whole of the difference release depends on: "docker
     * rm --volumes" takes a container's anonymous volumes with it and leaves
     * its named ones behind.
     *
     * @var array<string, array{anonymous: bool, container: string}>
     */
    private array $dockerVolumes = [];

    /**
     * Overrides for what the fake answers with; see answerFor().
     *
     * @var array<string, mixed>
     */
    private array $answers = [];

    /*
    |--------------------------------------------------------------------------
    | A workspace to provision
    |--------------------------------------------------------------------------
    */

    /**
     * Build a workspace exactly as a successful source acquisition leaves one:
     * a 0700 directory under the root, holding a Git checkout on a Factory
     * working branch at a known commit.
     */
    protected function prepareWorkspaceFixture(): Workspace
    {
        $this->devContainerRoot ??= $this->devContainerTemporaryDirectory('factory-devcontainers');
        config()->set('factory.workspace.root', $this->devContainerRoot);

        $id = (string) Str::ulid();
        $path = $this->devContainerRoot.'/'.$id;
        $repositoryPath = $path.'/repository';

        mkdir($repositoryPath, 0o700, true);

        $branch = Workspace::branchName($id);

        $this->runGit(['init', '-q', '-b', 'main', $repositoryPath]);
        $this->runGit(['-C', $repositoryPath, 'commit', '--allow-empty', '-q', '-m', 'first']);
        $this->runGit(['-C', $repositoryPath, 'checkout', '-q', '--no-track', '-b', $branch]);

        return new Workspace(
            id: $id,
            repositoryId: (string) Str::ulid(),
            path: $path,
            repositoryPath: $repositoryPath,
            reference: 'main',
            commit: $this->runGit(['-C', $repositoryPath, 'rev-parse', 'HEAD']),
            branch: $branch,
        );
    }

    /**
     * Mount a volume on a faked container, the way Docker reports one.
     *
     * Anonymous by default, which is what a mount with no source produces and
     * what a releasable development environment uses.
     */
    protected function mountVolume(
        string $containerId,
        string $name,
        bool $anonymous = true,
        string $destination = '/workspaces/repository/node_modules',
    ): void {
        $this->containers[$containerId]['Mounts'][] = [
            'Type' => 'volume',
            'Name' => $name,
            'Destination' => $destination,
            'RW' => true,
        ];

        $this->rememberVolume($name, $anonymous, $containerId);
    }

    /**
     * Give the faked daemon a volume without mounting it from here.
     *
     * For tests that describe a container's mounts themselves and only need
     * Docker to agree that the volume exists.
     */
    protected function rememberVolume(string $name, bool $anonymous = false, string $containerId = ''): void
    {
        $this->dockerVolumes[$name] = ['anonymous' => $anonymous, 'container' => $containerId];
    }

    /** Whether the faked daemon still holds a volume. */
    protected function volumeExists(string $name): bool
    {
        return isset($this->dockerVolumes[$name]);
    }

    /** Remove everything this trait created. */
    protected function discardDevContainerFixtures(): void
    {
        if (isset($this->devContainerRoot) && is_dir($this->devContainerRoot)) {
            exec('rm -rf '.escapeshellarg($this->devContainerRoot));
        }
    }

    /**
     * Write a Dev Container definition into an acquired checkout.
     *
     * The default is the smallest definition the specification allows. Tests
     * that care about the content — comments, unsafe requests — pass their own.
     */
    protected function writeDevContainerDefinition(Workspace $workspace, ?string $json = null): string
    {
        return $this->writeDevContainerDefinitionAt($workspace->repositoryPath, $json);
    }

    /** The same, addressed by path, for a repository that is not yet a workspace. */
    protected function writeDevContainerDefinitionAt(string $repositoryPath, ?string $json = null): string
    {
        $directory = $repositoryPath.'/.devcontainer';

        is_dir($directory) || mkdir($directory, 0o700, true);

        $path = $directory.'/devcontainer.json';

        file_put_contents($path, $json ?? '{"image": "mcr.microsoft.com/devcontainers/base:bookworm"}');

        return $path;
    }

    /**
     * Commit a Dev Container definition into a repository, so that cloning it
     * produces a checkout that declares its own development environment —
     * which is where a real repository's definition comes from.
     */
    protected function commitDevContainerDefinition(string $repositoryPath, ?string $json = null): void
    {
        $this->writeDevContainerDefinitionAt($repositoryPath, $json);

        $this->runGit(['-C', $repositoryPath, 'add', '.devcontainer/devcontainer.json']);
        $this->runGit(['-C', $repositoryPath, 'commit', '-q', '-m', 'Declare the development environment']);
    }

    /** Remove a committed Dev Container definition again. */
    protected function removeDevContainerDefinition(string $repositoryPath): void
    {
        $this->runGit(['-C', $repositoryPath, 'rm', '-q', '.devcontainer/devcontainer.json']);
        $this->runGit(['-C', $repositoryPath, 'commit', '-q', '-m', 'Remove the development environment']);
    }

    /*
    |--------------------------------------------------------------------------
    | The fake
    |--------------------------------------------------------------------------
    */

    /**
     * Fake the Dev Container CLI and the Docker CLI.
     *
     * Pass a workspace when the test has one in hand; omit it and the fake
     * resolves the workspace from each invocation's own arguments, which is
     * what tests of the administrative commands need — there, the workspace is
     * created by the command under test and the test never sees it until
     * afterwards.
     *
     * @param  array<string, mixed>  $answers  Overrides; see answerFor() for the keys.
     */
    protected function fakeDevContainerTooling(
        ?Workspace $workspace = null,
        array $answers = [],
        bool $preventStrayProcesses = true,
    ): void {
        $this->answers = array_merge($this->answers, $answers);

        if ($preventStrayProcesses) {
            Process::preventStrayProcesses();
        }

        Process::fake([
            "'devcontainer' *" => fn ($process) => $this->answerDevContainer($process, $workspace),
            "'docker' *" => fn ($process) => $this->answerDocker($process),
        ]);
    }

    /**
     * What the fake answers with for one workspace, unless a test says
     * otherwise.
     *
     * The defaults describe a healthy environment: a container running from
     * this workspace's checkout, on this workspace's working branch, at this
     * workspace's commit, writable by the development user.
     */
    private function answerFor(string $key, Workspace $workspace): mixed
    {
        if (array_key_exists($key, $this->answers)) {
            return $this->answers[$key];
        }

        return match ($key) {
            'containerWorkspaceFolder', 'toplevel' => '/workspaces/repository',
            'remoteUser' => 'vscode',
            'commit' => $workspace->commit,
            'branch' => $workspace->branch,
            'writable' => true,
            default => [],
        };
    }

    /** One faked Dev Container CLI invocation. */
    private function answerDevContainer($process, ?Workspace $workspace)
    {
        $arguments = $this->record($process);
        $subcommand = $arguments[1] ?? '';
        $workspace ??= $this->workspaceOf($arguments);

        if (isset($this->answers[$subcommand])) {
            $answer = $this->answers[$subcommand];

            return $answer instanceof \Closure ? $answer($process) : $answer;
        }

        return match ($subcommand) {
            'read-configuration' => Process::result((string) json_encode([
                'configuration' => array_merge(
                    ['image' => 'mcr.microsoft.com/devcontainers/base:bookworm'],
                    (array) $this->answerFor('configuration', $workspace),
                ),
                'mergedConfiguration' => array_merge(
                    ['image' => 'mcr.microsoft.com/devcontainers/base:bookworm', 'privileged' => false],
                    (array) $this->answerFor('mergedConfiguration', $workspace),
                ),
                'workspace' => [
                    'workspaceFolder' => $this->answerFor('containerWorkspaceFolder', $workspace),
                    'workspaceMount' => sprintf(
                        'type=bind,source=%s,target=%s,consistency=consistent',
                        $workspace->repositoryPath,
                        $this->answerFor('containerWorkspaceFolder', $workspace),
                    ),
                ],
            ])),
            'up' => $this->answerUp($arguments, $workspace),
            'exec' => $this->answerExec($arguments, $workspace),
            default => Process::result(''),
        };
    }

    /** Create a container the way "devcontainer up" does, and describe it. */
    private function answerUp(array $arguments, Workspace $workspace)
    {
        $containerId = str_pad(strtolower(substr(hash('sha256', $workspace->id), 0, 64)), 64, '0');

        $this->containers[$containerId] = array_replace_recursive([
            'Id' => $containerId,
            'State' => ['Running' => true, 'Status' => 'running'],
            'Config' => ['Labels' => $this->idLabelsOf($arguments)],
            'HostConfig' => [
                'Privileged' => false,
                'CapAdd' => null,
                'SecurityOpt' => null,
                'NetworkMode' => 'bridge',
                'PortBindings' => [],
            ],
            'Mounts' => [[
                'Type' => 'bind',
                'Source' => $workspace->repositoryPath,
                'Destination' => $this->answerFor('containerWorkspaceFolder', $workspace),
                'RW' => true,
            ]],
        ], (array) $this->answerFor('container', $workspace));

        return Process::result((string) json_encode([
            'outcome' => 'success',
            'containerId' => $containerId,
            'remoteUser' => $this->answerFor('remoteUser', $workspace),
            'remoteWorkspaceFolder' => $this->answerFor('containerWorkspaceFolder', $workspace),
        ]));
    }

    /** Answer one command run inside the container. */
    private function answerExec(array $arguments, Workspace $workspace)
    {
        $command = $this->commandAfterSeparator($arguments);
        $line = implode(' ', $command);

        if (isset($this->answers['execute'])) {
            return ($this->answers['execute'])($command);
        }

        return match (true) {
            $line === 'git rev-parse --show-toplevel HEAD' => Process::result(
                $this->answerFor('toplevel', $workspace)."\n".$this->answerFor('commit', $workspace)."\n"
            ),
            $line === 'git rev-parse --abbrev-ref HEAD' => Process::result(
                $this->answerFor('branch', $workspace)."\n"
            ),
            ($command[0] ?? '') === 'sh' => $this->answerFor('writable', $workspace)
                ? Process::result('factory')
                : Process::result(output: '', errorOutput: 'sh: 1: cannot create .factory-write-check: Read-only file system', exitCode: 2),
            default => Process::result(''),
        };
    }

    /**
     * The workspace one invocation is addressed to, read back off the command
     * line and out of the checkout it names.
     */
    private function workspaceOf(array $arguments): Workspace
    {
        $position = array_search('--workspace-folder', $arguments, true);
        $repositoryPath = $position === false ? '' : (string) ($arguments[$position + 1] ?? '');
        $labels = $this->idLabelsOf($arguments);

        return new Workspace(
            id: (string) ($labels[DevContainers::WORKSPACE_LABEL] ?? ''),
            repositoryId: '',
            path: dirname($repositoryPath),
            repositoryPath: $repositoryPath,
            reference: '',
            commit: $this->runGit(['-C', $repositoryPath, 'rev-parse', 'HEAD']),
            branch: $this->runGit(['-C', $repositoryPath, 'rev-parse', '--abbrev-ref', 'HEAD']),
        );
    }

    /** One faked Docker CLI invocation. */
    private function answerDocker($process)
    {
        $arguments = $this->record($process);
        $subcommand = implode(' ', array_slice($arguments, 1, 2));

        if (isset($this->answers['docker'])) {
            $answer = ($this->answers['docker'])($arguments);

            if ($answer !== null) {
                return $answer;
            }
        }

        return match (true) {
            str_starts_with($subcommand, 'inspect') => $this->answerInspect($arguments),
            str_starts_with($subcommand, 'ps') => Process::result(implode("\n", $this->containersMatching($arguments))),
            str_starts_with($subcommand, 'volume inspect') => $this->answerVolumeInspect($arguments),
            str_starts_with($subcommand, 'volume rm') => $this->answerVolumeRemoval($arguments),
            str_starts_with($subcommand, 'rm') => $this->answerContainerRemoval($arguments),
            str_starts_with($subcommand, 'stop') => Process::result(''),
            default => Process::result(''),
        };
    }

    /** A volume lookup: present or gone, which is how release tells them apart. */
    private function answerVolumeInspect(array $arguments)
    {
        $name = (string) end($arguments);

        return isset($this->dockerVolumes[$name])
            ? Process::result((string) json_encode([['Name' => $name, 'Driver' => 'local']]))
            : Process::result(output: '', errorOutput: 'Error: No such volume: '.$name, exitCode: 1);
    }

    private function answerVolumeRemoval(array $arguments)
    {
        unset($this->dockerVolumes[(string) end($arguments)]);

        return Process::result('');
    }

    /**
     * Remove a container the way "docker rm --volumes" does.
     *
     * Its anonymous volumes go with it; its named ones do not.
     */
    private function answerContainerRemoval(array $arguments)
    {
        $containerId = (string) end($arguments);

        if (in_array('--volumes', $arguments, true)) {
            $this->dockerVolumes = array_filter(
                $this->dockerVolumes,
                fn (array $volume) => ! ($volume['anonymous'] && $volume['container'] === $containerId),
            );
        }

        return Process::result('');
    }

    private function answerInspect(array $arguments)
    {
        $containerId = (string) end($arguments);

        return isset($this->containers[$containerId])
            ? Process::result((string) json_encode($this->containers[$containerId]))
            : Process::result(output: '', errorOutput: 'Error: No such container: '.$containerId, exitCode: 1);
    }

    /** Containers whose labels satisfy every "--filter label=" argument. */
    private function containersMatching(array $arguments): array
    {
        $required = [];

        foreach ($arguments as $index => $argument) {
            if ($argument === '--filter' && str_starts_with((string) ($arguments[$index + 1] ?? ''), 'label=')) {
                [$name, $value] = array_pad(explode('=', substr($arguments[$index + 1], 6), 2), 2, null);
                $required[$name] = $value;
            }
        }

        return array_keys(array_filter($this->containers, function (array $container) use ($required) {
            foreach ($required as $name => $value) {
                if (($container['Config']['Labels'][$name] ?? null) !== $value) {
                    return false;
                }
            }

            return true;
        }));
    }

    /*
    |--------------------------------------------------------------------------
    | Inspecting what was run
    |--------------------------------------------------------------------------
    */

    /** @return array<int, array{command: string, arguments: array, environment: array}> */
    protected function invocationsContaining(string $needle): array
    {
        return array_values(array_filter(
            $this->invocations,
            fn (array $invocation) => str_contains($invocation['command'], $needle),
        ));
    }

    protected function invocationContaining(string $needle): array
    {
        $matches = $this->invocationsContaining($needle);

        if ($matches === []) {
            throw new RuntimeException('No invocation contained ['.$needle.'].');
        }

        return $matches[0];
    }

    /** The identity labels one invocation carries, as a map. */
    protected function idLabelsOf(array $arguments): array
    {
        $labels = [];

        foreach ($arguments as $index => $argument) {
            if ($argument === '--id-label') {
                [$name, $value] = array_pad(explode('=', (string) ($arguments[$index + 1] ?? ''), 2), 2, '');
                $labels[$name] = $value;
            }
        }

        return $labels;
    }

    /** Everything after the "--" separator: the command itself. */
    protected function commandAfterSeparator(array $arguments): array
    {
        $position = array_search('--', $arguments, true);

        return $position === false ? [] : array_values(array_slice($arguments, $position + 1));
    }

    /** The label of a workspace's identity, as the CLI receives it. */
    protected function workspaceLabel(Workspace $workspace): string
    {
        return DevContainers::WORKSPACE_LABEL.'='.$workspace->id;
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function record($process): array
    {
        $arguments = array_map(strval(...), (array) $process->command);

        $this->invocations[] = [
            'command' => implode(' ', array_map(fn (string $a) => "'".$a."'", $arguments)),
            'arguments' => $arguments,
            'environment' => $process->environment,
            // Request bodies travel on standard input, deliberately, so that
            // a prompt never appears in a host process table. Capturing it
            // here is what lets a test assert both halves of that.
            'input' => is_string($process->input) ? $process->input : null,
        ];

        return $arguments;
    }

    /** Run Git for real, outside the facade and outside any fake. */
    private function runGit(array $arguments): string
    {
        $command = 'git -c user.name=Factory -c user.email=factory@example.test -c commit.gpgsign=false '
            .implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1';

        exec($command, $output, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException('Fixture Git command failed: '.implode(' ', $arguments));
        }

        return trim(implode("\n", $output));
    }

    private function devContainerTemporaryDirectory(string $prefix): string
    {
        $path = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(6));

        mkdir($path, 0o700, true);

        // macOS puts the system temporary directory behind a symlink, and the
        // Workspace Manager reports resolved paths.
        return realpath($path) ?: $path;
    }
}
