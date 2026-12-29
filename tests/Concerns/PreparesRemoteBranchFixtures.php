<?php

namespace Tests\Concerns;

use App\Models\Repository;
use Illuminate\Support\Facades\Process;

/**
 * A remote that behaves like GitHub does, without being GitHub.
 *
 * Publishing verification is a conversation with a remote about conditional
 * ref updates — create only if absent, delete only if unchanged — and faking
 * that conversation with canned answers would only assert what the test author
 * believed Git's ref leases do. So the fake intercepts the push and the
 * "ls-remote" the Workspace Manager runs, substitutes the fixture repository
 * for the "origin" remote, and runs the very same arguments against it with
 * real Git. The lease semantics under test are then Git's own.
 *
 * Every intercepted invocation is recorded with its environment, which is what
 * makes command construction and credential isolation assertable.
 *
 * It also fakes the pull request read, which is the other GitHub call
 * verification makes. Nothing here needs the network, a credential or Docker.
 */
trait PreparesRemoteBranchFixtures
{
    /** Any Git invocation carrying the "push" subcommand. */
    private const GIT_PUSH = "*'push'*";

    /** Any Git invocation carrying the "ls-remote" subcommand. */
    private const GIT_LS_REMOTE = "*'ls-remote'*";

    /** Every intercepted remote invocation: arguments, environment, command line. */
    protected array $remoteInvocations = [];

    /**
     * Intercept the remote operations, performing them against the fixture.
     *
     * @param  int|null  $pullRequests  How many pull requests the read returns; null to fail it.
     */
    protected function fakeRemoteOperations(int $pullRequests = 0): void
    {
        Process::fake([
            // Registered before the general "gh api" handler, which the Git
            // fixtures install and which would otherwise answer this with
            // repository metadata.
            "*'repos/*/pulls*" => Process::result((string) json_encode(
                array_fill(0, $pullRequests, ['number' => 1, 'state' => 'open']),
            )),
            self::GIT_PUSH => fn ($process) => $this->againstTheFixtureRemote($process),
            self::GIT_LS_REMOTE => fn ($process) => $this->againstTheFixtureRemote($process),
        ]);
    }

    /** Make the pull request read fail the way GitHub refuses one. */
    protected function fakeUnreadablePullRequests(string $output = 'gh: HTTP 403'): void
    {
        Process::fake([
            "*'repos/*/pulls*" => Process::result(output: '', errorOutput: $output, exitCode: 1),
        ]);
    }

    /** Make the push fail, with output the real thing would have printed. */
    protected function fakeRejectedPush(string $output): void
    {
        Process::fake([
            self::GIT_PUSH => Process::result(output: '', errorOutput: $output, exitCode: 1),
        ]);
    }

    /**
     * Run one intercepted invocation against the fixture repository.
     *
     * The only substitution is the destination: the registered GitHub clone
     * URL the Workspace Manager addresses becomes the fixture path. Every
     * other argument — the refspec, the lease, "--atomic", "--porcelain" — is
     * the one it constructed, so what is exercised is the real command, and
     * the porcelain output the parser reads is Git's own.
     */
    private function againstTheFixtureRemote($process)
    {
        $arguments = array_map(strval(...), (array) $process->command);

        $this->remoteInvocations[] = [
            'command' => implode(' ', array_map(fn (string $a) => "'".$a."'", $arguments)),
            'arguments' => $arguments,
            'environment' => $process->environment,
        ];

        $mapped = array_map(
            fn (string $a) => str_starts_with($a, 'https://github.com/') || $a === 'origin' ? $this->origin : $a,
            $arguments,
        );

        exec(
            'GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null GIT_TERMINAL_PROMPT=0 '
                .implode(' ', array_map(escapeshellarg(...), $mapped)).' 2>&1',
            $output,
            $exitCode,
        );

        return Process::result(output: implode("\n", $output), exitCode: $exitCode);
    }

    /*
    |--------------------------------------------------------------------------
    | Reading the fixture remote back
    |--------------------------------------------------------------------------
    */

    /** What the fixture remote says a branch points at, or null. */
    protected function remoteBranch(string $branch): ?string
    {
        exec(
            'git -C '.escapeshellarg($this->origin).' rev-parse --verify --quiet '
                .escapeshellarg('refs/heads/'.$branch).' 2>/dev/null',
            $output,
            $exitCode,
        );

        return $exitCode === 0 ? trim(implode('', $output)) : null;
    }

    /** Every branch the fixture remote has. */
    protected function remoteBranches(): array
    {
        exec(
            'git -C '.escapeshellarg($this->origin).' for-each-ref --format='
                .escapeshellarg('%(refname:short)').' refs/heads',
            $output,
        );

        return array_map(trim(...), $output);
    }

    /** Invocations whose command line contains a needle. */
    protected function remoteInvocationsContaining(string $needle): array
    {
        return array_values(array_filter(
            $this->remoteInvocations,
            fn (array $invocation) => str_contains($invocation['command'], $needle),
        ));
    }

    /** The one registered repository's token, as the fixtures store it. */
    protected function tokenOf(Repository $repository): string
    {
        return (string) $repository->accessToken();
    }
}
