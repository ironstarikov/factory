<?php

namespace Tests\Concerns;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\Process as HostProcess;

/**
 * Real Git, and the candidate inspection's own script run against a checkout on
 * this host instead of in a container.
 */
trait InspectsCandidates
{
    /** @param  array<int, string>  $arguments  One "docker exec". Null when it is not an inspection. */
    protected function inspectOnHost(array $arguments, string $repositoryPath): ?ProcessResult
    {
        $at = array_find_key($arguments, fn (string $argument): bool => str_contains($argument, 'candidate=inspected'));

        if ($at === null) {
            return null;
        }

        [$script, $name, , $source] = array_slice($arguments, $at, 4);
        $process = new HostProcess(['sh', '-c', $script, $name, $repositoryPath, $source], env: [
            'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1',
        ]);
        $process->run();

        return Process::result($process->getOutput(), $process->getErrorOutput(), (int) $process->getExitCode());
    }

    /** A checkout with one commit, on a branch of its own. Answers the commit. */
    protected function createCheckout(string $path, string $branch): string
    {
        $this->inGit($path, 'init', '-q', '-b', 'main');
        file_put_contents($path.'/app.txt', "original\n");
        file_put_contents($path.'/.gitignore', "ignored/\n");
        $this->inGit($path, 'add', '.');
        $this->inGit($path, 'commit', '-q', '-m', 'first');
        $this->inGit($path, 'checkout', '-q', '-b', $branch);

        return $this->inGit($path, 'rev-parse', 'HEAD');
    }

    protected function commitChange(string $path, string $contents = "changed\n", string $file = 'app.txt'): string
    {
        file_put_contents($path.'/'.$file, $contents);
        $this->inGit($path, 'add', $file);
        $this->inGit($path, 'commit', '-q', '-m', 'change');

        return $this->inGit($path, 'rev-parse', 'HEAD');
    }

    protected function inGit(string $path, string ...$arguments): string
    {
        $process = new HostProcess([
            'git', '-c', 'user.name=Factory', '-c', 'user.email=factory@example.test', '-c', 'commit.gpgsign=false',
            '-C', $path, ...$arguments,
        ], env: ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1']);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Fixture Git command failed: '.$process->getErrorOutput());
        }

        return trim($process->getOutput());
    }
}
