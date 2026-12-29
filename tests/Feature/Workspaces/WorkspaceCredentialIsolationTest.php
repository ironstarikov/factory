<?php

namespace Tests\Feature\Workspaces;

use App\Models\Repository;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Where the repository credential goes, and where it must not.
 *
 * Unlike the behavioural suite, this one fakes every single subprocess, which
 * is what makes it possible to inspect each invocation: Laravel records the
 * command line and the environment of a faked process, and those two things
 * are precisely the surfaces a token must not appear on.
 *
 * The clone is the only operation that needs to authenticate. Everything else
 * happens inside a directory the Factory already owns, so everything else runs
 * without the token — and with any ambient token actively removed, because the
 * host's environment is not this application's to trust.
 */
class WorkspaceCredentialIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789';

    private const COMMIT = '1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b1f0c9c3b';

    private Repository $repository;

    /** Every faked invocation: its command line and its environment. */
    private array $invocations = [];

    /** What the manager last asked for, so the fake can answer consistently. */
    private string $branch = '';

    private string $origin = '';

    protected function setUp(): void
    {
        parent::setUp();

        Process::preventStrayProcesses();
        Http::preventStrayRequests();

        $this->repository = Repository::factory()->create([
            'github_id' => 987654321,
            'name' => 'ironstarikov/factory',
            'clone_url' => 'https://github.com/ironstarikov/factory.git',
            'default_branch' => 'main',
            'access_token' => self::TOKEN,
        ]);

        Process::fake(fn ($process) => $this->answer($process));
    }

    /*
    |--------------------------------------------------------------------------
    | The credential reaches exactly one subprocess
    |--------------------------------------------------------------------------
    */

    public function test_only_the_github_call_and_the_clone_receive_the_token(): void
    {
        $this->checkout();

        $authenticated = $this->invocationsWhere(fn (array $i) => ($i['environment']['GH_TOKEN'] ?? null) === self::TOKEN);

        $this->assertCount(2, $authenticated);
        $this->assertStringContainsString("'gh' 'api'", $authenticated[0]['command']);
        $this->assertStringContainsString("'clone'", $authenticated[1]['command']);
    }

    public function test_local_git_operations_run_with_the_token_actively_removed(): void
    {
        $this->checkout();

        $local = $this->invocationsWhere(fn (array $i) => ! str_contains($i['command'], "'clone'")
            && ! str_contains($i['command'], "'gh' 'api'"));

        $this->assertNotEmpty($local);

        foreach ($local as $invocation) {
            // False is a removal, not an empty value: an ambient GH_TOKEN on
            // the host must not survive into a local operation.
            $this->assertFalse($invocation['environment']['GH_TOKEN']);
            $this->assertFalse($invocation['environment']['GITHUB_TOKEN']);
        }
    }

    public function test_no_token_ever_appears_on_a_command_line(): void
    {
        $this->checkout();

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString(self::TOKEN, $invocation['command']);
            $this->assertStringNotContainsString('github_pat_', $invocation['command']);
        }
    }

    public function test_the_clone_url_on_the_command_line_carries_no_credential(): void
    {
        $this->checkout();

        $clone = $this->invocationsWhere(fn (array $i) => str_contains($i['command'], "'clone'"))[0];

        $this->assertStringContainsString("'https://github.com/ironstarikov/factory.git'", $clone['command']);
        $this->assertStringNotContainsString('@github.com', $clone['command']);
    }

    /*
    |--------------------------------------------------------------------------
    | Nothing global is read or written
    |--------------------------------------------------------------------------
    */

    public function test_the_global_and_system_git_configuration_are_disabled_for_every_invocation(): void
    {
        $this->checkout();

        foreach ($this->invocations as $invocation) {
            if (! str_starts_with($invocation['command'], "'git'")) {
                continue;
            }

            $this->assertSame('/dev/null', $invocation['environment']['GIT_CONFIG_GLOBAL']);
            $this->assertSame('/dev/null', $invocation['environment']['GIT_CONFIG_SYSTEM']);
            $this->assertSame('1', $invocation['environment']['GIT_CONFIG_NOSYSTEM']);
            $this->assertFalse($invocation['environment']['GIT_CONFIG_PARAMETERS']);
        }
    }

    public function test_no_git_or_github_configuration_is_ever_written(): void
    {
        $this->checkout();

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString("'--global'", $invocation['command']);
            $this->assertStringNotContainsString("'--system'", $invocation['command']);
            $this->assertStringNotContainsString("'config'", $invocation['command']);
            $this->assertStringNotContainsString("'auth' 'login'", $invocation['command']);
        }
    }

    public function test_inherited_credential_helpers_cannot_answer_for_the_factory(): void
    {
        $this->checkout();

        $clone = $this->invocationsWhere(fn (array $i) => str_contains($i['command'], "'clone'"))[0];

        // The helper list is emptied, then given exactly one entry scoped to
        // the one host this Factory talks to.
        $this->assertStringContainsString("'credential.helper='", $clone['command']);
        $this->assertStringContainsString("'credential.https://github.com.helper=!gh auth git-credential'", $clone['command']);

        // Nothing may answer by asking a human, and nothing may redirect an
        // authenticated fetch somewhere else.
        $this->assertSame('0', $clone['environment']['GIT_TERMINAL_PROMPT']);
        $this->assertFalse($clone['environment']['GIT_ASKPASS']);
        $this->assertStringContainsString("'http.followRedirects=false'", $clone['command']);
    }

    /*
    |--------------------------------------------------------------------------
    | Concurrency
    |--------------------------------------------------------------------------
    */

    public function test_two_repositories_authenticate_with_their_own_credentials(): void
    {
        $other = Repository::factory()->create([
            'github_id' => 123456789,
            'name' => 'ironstarikov/other',
            'clone_url' => 'https://github.com/ironstarikov/other.git',
            'default_branch' => 'main',
            'access_token' => 'github_pat_22OTHEROTHEROTHEROTHEROTHEROTHEROTHER00',
        ]);

        $this->checkout();
        $this->checkout($other);

        $tokens = array_values(array_unique(array_filter(
            array_map(fn (array $i) => $i['environment']['GH_TOKEN'], $this->invocations),
            fn ($token) => $token !== false,
        )));

        sort($tokens);

        $this->assertSame([self::TOKEN, $other->accessToken()], $tokens);
    }

    /*
    |--------------------------------------------------------------------------
    | What the caller is handed back
    |--------------------------------------------------------------------------
    */

    public function test_the_returned_workspace_carries_no_credential(): void
    {
        $workspace = $this->checkout();

        $this->assertStringNotContainsString(self::TOKEN, serialize($workspace));
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($workspace));
    }

    /**
     * A failing Git command prints the URL and headers it used; some print
     * more. None of it may reach the message an administrator reads.
     */
    public function test_a_failure_message_never_quotes_subprocess_output(): void
    {
        $leak = "fatal: Authentication failed\nAuthorization: Bearer ".self::TOKEN;

        Process::fake(fn ($process) => str_contains((string) $this->commandLine($process), "'clone'")
            ? Process::result(output: $leak, errorOutput: $leak, exitCode: 128)
            : $this->answer($process));

        try {
            $this->checkout();
            $this->fail('The checkout was expected to fail.');
        } catch (WorkspaceException $e) {
            $this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
            $this->assertStringNotContainsString('Authorization', $e->getMessage());
            $this->assertStringContainsString('GitHub rejected the registered credential', $e->getMessage());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The fake
    |--------------------------------------------------------------------------
    */

    /**
     * Answer one faked invocation the way the real tool would, and record it.
     *
     * Every Git command the Workspace Manager runs is answered here, which is
     * what makes a whole successful preparation observable without a single
     * real process.
     */
    private function answer($process)
    {
        $command = $this->commandLine($process);

        $this->invocations[] = ['command' => $command, 'environment' => $process->environment];

        // Remembered as they go past, so the verification queries below are
        // answered with what this very preparation asked for rather than with
        // whatever an earlier one did.
        if (str_contains($command, "'clone'")) {
            $this->origin = $this->argumentMatching($process, '#^https://#') ?? '';
        }

        if (str_contains($command, "'checkout'")) {
            $this->branch = $this->argumentMatching($process, '#^factory/#') ?? '';
        }

        return match (true) {
            str_contains($command, "'gh' 'api'") => Process::result($this->metadata($command)),
            str_contains($command, "'clone'") => Process::result(''),
            str_contains($command, "'refs/tags/main^{commit}'") => Process::result(output: '', errorOutput: '', exitCode: 1),
            str_contains($command, "^{commit}'") => Process::result(self::COMMIT."\n"),
            str_contains($command, "'--abbrev-ref'") => Process::result($this->branch."\n"),
            str_contains($command, "'status'") => Process::result(''),
            str_contains($command, "'get-url'") => Process::result($this->origin."\n"),
            default => Process::result(''),
        };
    }

    /** The first argument of an invocation matching a pattern. */
    private function argumentMatching($process, string $pattern): ?string
    {
        foreach ((array) $process->command as $argument) {
            if (preg_match($pattern, $argument) === 1) {
                return $argument;
            }
        }

        return null;
    }

    private function metadata(string $command): string
    {
        $repository = str_contains($command, 'ironstarikov/other')
            ? Repository::query()->where('name', 'ironstarikov/other')->sole()
            : $this->repository;

        return (string) json_encode([
            'id' => $repository->github_id,
            'full_name' => $repository->name,
            'clone_url' => $repository->clone_url,
            'default_branch' => $repository->default_branch,
        ]);
    }

    private function commandLine($process): string
    {
        return implode(' ', array_map(
            fn (string $argument) => "'".$argument."'",
            (array) $process->command,
        ));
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

    private function checkout(?Repository $repository = null)
    {
        config()->set('factory.workspace.root', $root = sys_get_temp_dir().'/factory-isolation-'.bin2hex(random_bytes(6)));
        mkdir($root, 0o700, true);

        try {
            return $this->manager()->checkout($repository ?? $this->repository);
        } finally {
            exec('rm -rf '.escapeshellarg($root));
        }
    }

    /** @return array<int, array{command: string, environment: array}> */
    private function invocationsWhere(callable $matches): array
    {
        return array_values(array_filter($this->invocations, $matches));
    }
}
