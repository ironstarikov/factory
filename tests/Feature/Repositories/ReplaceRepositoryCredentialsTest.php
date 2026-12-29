<?php

namespace Tests\Feature\Repositories;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * php artisan factory:repository:credentials — rotating a stored token.
 *
 * The invariant under test throughout: a working credential is never thrown
 * away for one that has not been proven, so every failure path leaves the
 * registry exactly as it found it.
 */
class ReplaceRepositoryCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private const GH_API = "'gh' 'api' *";

    private const ORIGINAL = 'github_pat_the_original_credential';

    private const REPLACEMENT = 'github_pat_the_replacement_credential';

    private Repository $repository;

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
            'access_token' => self::ORIGINAL,
            'enabled' => true,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Successful replacement
    |--------------------------------------------------------------------------
    */

    public function test_a_validated_replacement_credential_is_stored(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->replace()->assertSuccessful();

        $this->assertSame(self::REPLACEMENT, $this->repository->fresh()->accessToken());
    }

    public function test_the_replacement_credential_is_encrypted_at_rest(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->replace()->assertSuccessful();

        $stored = DB::table('repositories')->value('access_token');

        $this->assertNotSame(self::REPLACEMENT, $stored);
        $this->assertStringNotContainsString(self::REPLACEMENT, $stored);
        $this->assertSame(self::REPLACEMENT, decrypt($stored, false));
    }

    public function test_the_replacement_is_validated_with_the_new_token_not_the_stored_one(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->replace()->assertSuccessful();

        Process::assertRan(fn ($process) => $process->environment['GH_TOKEN'] === self::REPLACEMENT);
        Process::assertDidntRun(fn ($process) => ($process->environment['GH_TOKEN'] ?? null) === self::ORIGINAL);
    }

    public function test_replacement_changes_neither_the_enabled_state_nor_the_metadata(): void
    {
        // GitHub reports a renamed repository under the same GitHub ID.
        Process::fake([self::GH_API => Process::result($this->metadata([
            'full_name' => 'ironstarikov/renamed',
            'default_branch' => 'trunk',
        ]))]);

        $this->replace()->assertSuccessful();

        $fresh = $this->repository->fresh();

        $this->assertTrue($fresh->enabled);
        $this->assertSame('ironstarikov/factory', $fresh->name);
        $this->assertSame('main', $fresh->default_branch);
        $this->assertSame($this->repository->id, $fresh->id);
    }

    public function test_replacement_says_that_it_is_not_a_verification(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->replace()
            ->expectsOutputToContain('re-verification')
            ->assertSuccessful();
    }

    public function test_no_token_is_ever_displayed(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->replace()
            ->doesntExpectOutputToContain(self::ORIGINAL)
            ->doesntExpectOutputToContain(self::REPLACEMENT)
            ->doesntExpectOutputToContain('github_pat_')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | Refused replacement
    |--------------------------------------------------------------------------
    */

    public function test_an_unknown_internal_identifier_is_refused(): void
    {
        Process::fake();

        $this->artisan('factory:repository:credentials', ['repository' => '01JQZZZZZZZZZZZZZZZZZZZZZZ'])
            ->expectsOutputToContain('No repository is registered')
            ->assertFailed();

        Process::assertNothingRan();
        $this->assertSame(self::ORIGINAL, $this->repository->fresh()->accessToken());
    }

    public function test_an_invalid_replacement_preserves_the_existing_credential(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            errorOutput: 'gh: Bad credentials (HTTP 401)',
            exitCode: 1,
        )]);

        $this->replace()
            ->expectsOutputToContain('GitHub rejected the supplied token')
            ->expectsOutputToContain('existing credential was kept')
            ->assertFailed();

        $this->assertSame(self::ORIGINAL, $this->repository->fresh()->accessToken());
    }

    public function test_an_empty_replacement_preserves_the_existing_credential(): void
    {
        Process::fake();

        $this->replace('')
            ->expectsOutputToContain('No GitHub personal access token was supplied')
            ->assertFailed();

        Process::assertNothingRan();
        $this->assertSame(self::ORIGINAL, $this->repository->fresh()->accessToken());
    }

    public function test_a_replacement_token_for_a_different_repository_is_refused(): void
    {
        // A valid token, scoped to the wrong repository: the easiest mistake
        // to make with a fine-grained PAT, and the one that would otherwise
        // leave a registration pointing at a credential that cannot see it.
        Process::fake([self::GH_API => Process::result($this->metadata([
            'id' => 111222333,
            'full_name' => 'someone-else/other',
        ]))]);

        $this->replace()
            ->expectsOutputToContain('is not the repository registered')
            ->assertFailed();

        $this->assertSame(self::ORIGINAL, $this->repository->fresh()->accessToken());
        $this->assertSame(987654321, $this->repository->fresh()->github_id);
    }

    public function test_malformed_metadata_preserves_the_existing_credential(): void
    {
        Process::fake([self::GH_API => Process::result('<html>502 Bad Gateway</html>')]);

        $this->replace()
            ->expectsOutputToContain('could not understand')
            ->assertFailed();

        $this->assertSame(self::ORIGINAL, $this->repository->fresh()->accessToken());
    }

    public function test_a_github_call_that_never_returns_preserves_the_existing_credential(): void
    {
        config()->set('factory.repositories.timeout', 15);

        Process::fake([self::GH_API => fn () => $this->timedOut()]);

        $this->replace()
            ->expectsOutputToContain('did not answer within 15 seconds')
            ->assertFailed();

        $this->assertSame(self::ORIGINAL, $this->repository->fresh()->accessToken());
    }

    public function test_a_failing_github_command_never_echoes_what_it_printed(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            errorOutput: 'gh: HTTP 401; Authorization: token '.self::REPLACEMENT,
            exitCode: 1,
        )]);

        $this->replace()
            ->doesntExpectOutputToContain(self::REPLACEMENT)
            ->doesntExpectOutputToContain('Authorization')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function replace(string $token = self::REPLACEMENT)
    {
        return $this->artisan('factory:repository:credentials', ['repository' => $this->repository->id])
            ->expectsQuestion('Replacement GitHub personal access token for [ironstarikov/factory]', $token);
    }

    /** @param  array<string, mixed>  $overrides */
    /**
     * One "gh api repos/…" response.
     *
     * The clone URL follows the name unless a test overrides it explicitly,
     * because GitHub's own do: a clone URL naming a different repository than
     * the response it arrived in is malformed metadata, not a rename.
     */
    private function metadata(array $overrides = []): string
    {
        $name = $overrides['full_name'] ?? 'ironstarikov/factory';

        return (string) json_encode(array_merge([
            'id' => 987654321,
            'full_name' => $name,
            'clone_url' => 'https://github.com/'.$name.'.git',
            'default_branch' => 'main',
        ], $overrides));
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
