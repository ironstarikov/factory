<?php

namespace Tests\Concerns;

use App\Models\Repository;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * A real Git repository on disk, and a workspace root to clone it into.
 *
 * Workspace preparation is almost entirely a conversation with Git, and a test
 * that fakes that conversation only asserts what the test author believed Git
 * would say. So the tests that care about behaviour — reference resolution,
 * branch creation, checkout verification — run real Git against a repository
 * built here, and fake exactly one command: the clone, which is the only one
 * that would otherwise reach GitHub. The fake performs a genuine local clone
 * and then points its origin at the registered URL, which is what an
 * authenticated clone would have produced.
 *
 * Nothing here needs network access, GitHub credentials, or anything on the
 * host beyond Git itself.
 */
trait PreparesGitFixtures
{
    /** Stands in for the sysadmin-provisioned workspace root. */
    private string $workspaceRoot;

    /** The repository the faked clone copies from. */
    private string $origin;

    /** Commits in the fixture, by the name this trait gave them. */
    private array $commits = [];

    /** The command line a "gh api …" invocation is escaped into. */
    private const GH_API = "'gh' 'api' *";

    /** Any Git invocation carrying the "clone" subcommand. */
    private const GIT_CLONE = "*'clone'*";

    /**
     * Provision a workspace root and build the fixture repository.
     *
     * The fixture carries one of everything the Workspace Manager claims to
     * support, plus the two cases ambiguity can take:
     *
     *   main              two commits
     *   feature/widget    a second branch at main's tip
     *   v1.0.0            an annotated tag on the first commit
     *   agreed            a branch and a tag on the same commit
     *   ambiguous         a branch and a tag on different commits
     */
    protected function prepareGitFixtures(): void
    {
        $this->workspaceRoot = $this->temporaryDirectory('factory-workspaces');
        $this->origin = $this->temporaryDirectory('factory-origin');

        config()->set('factory.workspace.root', $this->workspaceRoot);

        $this->git(['init', '-q', '-b', 'main', $this->origin]);
        $this->inOrigin(['commit', '--allow-empty', '-q', '-m', 'first']);
        $this->inOrigin(['tag', '-a', 'v1.0.0', '-m', 'release']);
        $this->inOrigin(['commit', '--allow-empty', '-q', '-m', 'second']);
        $this->inOrigin(['branch', 'feature/widget']);
        $this->inOrigin(['branch', 'agreed', 'main~1']);
        $this->inOrigin(['tag', 'agreed', 'main~1']);
        $this->inOrigin(['branch', 'ambiguous', 'main']);
        $this->inOrigin(['tag', 'ambiguous', 'main~1']);

        $this->commits = [
            'first' => $this->inOrigin(['rev-parse', 'main~1']),
            'second' => $this->inOrigin(['rev-parse', 'main']),
        ];
    }

    /** Remove everything this trait created. */
    protected function discardGitFixtures(): void
    {
        foreach ([$this->workspaceRoot ?? null, $this->origin ?? null] as $directory) {
            if ($directory !== null && is_dir($directory)) {
                exec('rm -rf '.escapeshellarg($directory));
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fakes
    |--------------------------------------------------------------------------
    */

    /**
     * Fake the two commands that would otherwise leave this machine.
     *
     * Stray processes are deliberately *not* prevented: every other Git
     * command the Workspace Manager runs is meant to run, against the clone the
     * fake below produced.
     */
    protected function fakeGitHubAndClone(?Repository $repository = null, array $metadata = []): void
    {
        Process::fake([
            self::GH_API => Process::result($this->metadata($repository, $metadata)),
            self::GIT_CLONE => fn ($process) => $this->performLocalClone($process, $repository),
        ]);
    }

    /** Fake a clone that fails, with output the real thing would have printed. */
    protected function fakeFailingClone(?Repository $repository, string $output, int $exitCode = 128): void
    {
        Process::fake([
            self::GH_API => Process::result($this->metadata($repository)),
            self::GIT_CLONE => Process::result(output: '', errorOutput: $output, exitCode: $exitCode),
        ]);
    }

    /**
     * Stand in for an authenticated clone with a real local one.
     *
     * The origin URL is then set to the registered one, because that is what
     * the real command would have recorded and what the Workspace Manager
     * verifies. Git is invoked directly rather than through the facade: the
     * facade is faked, and this is the fake.
     */
    private function performLocalClone($process, ?Repository $repository)
    {
        $destination = (string) collect((array) $process->command)->last();

        $this->git(['clone', '--quiet', '--no-hardlinks', '--', $this->origin, $destination]);

        if ($repository !== null) {
            $this->git(['-C', $destination, 'remote', 'set-url', 'origin', $repository->clone_url]);
        }

        return Process::result(output: '', exitCode: 0);
    }

    /** One "gh api repos/…" response describing a registered repository. */
    protected function metadata(?Repository $repository, array $overrides = []): string
    {
        return (string) json_encode(array_merge([
            'id' => $repository?->github_id ?? 987654321,
            'full_name' => $repository?->name ?? 'ironstarikov/factory',
            'clone_url' => $repository?->clone_url ?? 'https://github.com/ironstarikov/factory.git',
            'default_branch' => $repository?->default_branch ?? 'main',
        ], $overrides));
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** Read one fact out of a prepared checkout, with real Git. */
    protected function inCheckout(string $path, array $arguments): string
    {
        return $this->git(['-C', $path, ...$arguments]);
    }

    private function inOrigin(array $arguments): string
    {
        return $this->git(['-C', $this->origin, ...$arguments]);
    }

    /**
     * Run Git for real, outside the facade and outside any fake.
     *
     * The identity and signing options are passed per invocation so the suite
     * does not depend on — or touch — whatever is in the host's Git
     * configuration.
     */
    private function git(array $arguments): string
    {
        $command = 'git -c user.name=Factory -c user.email=factory@example.test -c commit.gpgsign=false '
            .implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>&1';

        exec($command, $output, $exitCode);

        if ($exitCode !== 0) {
            throw new RuntimeException('Fixture Git command failed: '.implode(' ', $arguments));
        }

        return trim(implode("\n", $output));
    }

    private function temporaryDirectory(string $prefix): string
    {
        $path = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(6));

        mkdir($path, 0o700, true);

        // macOS puts the system temporary directory behind a symlink, and the
        // Workspace Manager reports resolved paths.
        return realpath($path) ?: $path;
    }
}
