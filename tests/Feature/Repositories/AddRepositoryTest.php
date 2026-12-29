<?php

namespace Tests\Feature\Repositories;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * php artisan factory:repository:add — registering a repository.
 *
 * Every GitHub call is faked and stray processes are prevented, so the suite
 * never reaches the network and an unfaked command fails the test instead of
 * escaping to the host. What is asserted here is mostly about the credential:
 * where it travels, where it is stored, and what happens when it is wrong.
 */
class AddRepositoryTest extends TestCase
{
    use RefreshDatabase;

    /** The command line "gh api …" is escaped into, used to match fakes. */
    private const GH_API = "'gh' 'api' *";

    private const TOKEN = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789';

    protected function setUp(): void
    {
        parent::setUp();

        Process::preventStrayProcesses();
        Http::preventStrayRequests();
    }

    /*
    |--------------------------------------------------------------------------
    | Successful registration
    |--------------------------------------------------------------------------
    */

    public function test_a_repository_is_registered_with_the_metadata_github_reports(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->artisan('factory:repository:add', ['repository' => 'ironstarikov/factory'])
            ->expectsQuestion('GitHub personal access token for [ironstarikov/factory]', self::TOKEN)
            ->assertSuccessful();

        $repository = Repository::sole();

        // GitHub's answer is authoritative, not what was typed: the canonical
        // name here differs in case from the argument.
        $this->assertSame(987654321, $repository->github_id);
        $this->assertSame('ironstarikov/factory', $repository->name);
        $this->assertSame('https://github.com/ironstarikov/factory.git', $repository->clone_url);
        $this->assertSame('main', $repository->default_branch);
        $this->assertNotNull($repository->id);
    }

    public function test_the_authoritative_name_is_githubs_own_not_the_argument(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata(['full_name' => 'ironstarikov/Factory']))]);

        $this->register('ironstarikov/factory')->assertSuccessful();

        $this->assertSame('ironstarikov/Factory', Repository::sole()->name);
    }

    public function test_a_newly_registered_repository_is_disabled(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        $this->assertFalse(Repository::sole()->enabled);
    }

    public function test_registration_says_that_metadata_access_is_not_operational_access(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()
            ->expectsOutputToContain('disabled')
            ->expectsOutputToContain('repository verification')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | The credential
    |--------------------------------------------------------------------------
    */

    public function test_the_token_is_collected_interactively_and_never_echoed(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()
            ->doesntExpectOutputToContain(self::TOKEN)
            ->doesntExpectOutputToContain('github_pat_')
            ->assertSuccessful();
    }

    public function test_the_credential_is_encrypted_at_rest(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        // Read around Eloquent entirely: the cast is exactly what is under
        // test, so asking the model would prove nothing.
        $stored = DB::table('repositories')->value('access_token');

        $this->assertNotNull($stored);
        $this->assertNotSame(self::TOKEN, $stored);
        $this->assertStringNotContainsString(self::TOKEN, $stored);
        $this->assertStringNotContainsString('github_pat_', $stored);
        $this->assertSame(self::TOKEN, decrypt($stored, false));
    }

    public function test_the_credential_decrypts_through_eloquent(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        $this->assertSame(self::TOKEN, Repository::sole()->accessToken());
    }

    public function test_the_credential_is_excluded_from_serialisation(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        $repository = Repository::sole();

        $this->assertArrayNotHasKey('access_token', $repository->toArray());
        $this->assertStringNotContainsString(self::TOKEN, $repository->toJson());
        $this->assertStringNotContainsString(self::TOKEN, json_encode($repository));
        $this->assertStringNotContainsString(self::TOKEN, serialize($repository->withoutRelations()));
    }

    public function test_the_token_reaches_github_through_the_subprocess_environment_only(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        Process::assertRan(function ($process) {
            $command = $process->command;

            $this->assertIsArray($command, 'Arguments must be passed as a list, never as a shell string.');

            foreach ($command as $argument) {
                $this->assertStringNotContainsString(self::TOKEN, $argument);
            }

            return $process->environment['GH_TOKEN'] === self::TOKEN;
        });
    }

    public function test_interactive_github_cli_prompts_are_disabled(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        Process::assertRan(fn ($process) => $process->environment['GH_PROMPT_DISABLED'] === '1');
    }

    public function test_the_github_call_is_bounded_by_the_configured_timeout(): void
    {
        config()->set('factory.repositories.timeout', 9);

        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register()->assertSuccessful();

        Process::assertRan(fn ($process) => $process->timeout === 9);
    }

    public function test_two_repositories_authenticate_with_their_own_credentials(): void
    {
        Process::fake([
            "'gh' 'api' '-H' * 'repos/ironstarikov/factory'" => Process::result($this->metadata()),
            "'gh' 'api' '-H' * 'repos/ironstarikov/other'" => Process::result($this->metadata([
                'id' => 111222333,
                'full_name' => 'ironstarikov/other',
                'clone_url' => 'https://github.com/ironstarikov/other.git',
            ])),
        ]);

        $this->register('ironstarikov/factory', 'token-one')->assertSuccessful();
        $this->register('ironstarikov/other', 'token-two')->assertSuccessful();

        // Each subprocess carried its own credential. Nothing global was read
        // or written, so neither registration could affect the other.
        Process::assertRan(fn ($process) => in_array('repos/ironstarikov/factory', $process->command, true)
            && $process->environment['GH_TOKEN'] === 'token-one');

        Process::assertRan(fn ($process) => in_array('repos/ironstarikov/other', $process->command, true)
            && $process->environment['GH_TOKEN'] === 'token-two');

        $this->assertSame(
            ['token-one', 'token-two'],
            Repository::query()->orderBy('name')->get()->map->accessToken()->all(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Refused registration
    |--------------------------------------------------------------------------
    */

    public function test_an_invalid_repository_name_is_refused_before_a_token_is_requested(): void
    {
        Process::fake();

        $this->artisan('factory:repository:add', ['repository' => 'not-a-repository'])
            ->expectsOutputToContain('owner/repository')
            ->assertFailed();

        Process::assertNothingRan();
        $this->assertSame(0, Repository::count());
    }

    public function test_an_unsafe_repository_argument_never_reaches_a_shell(): void
    {
        Process::fake();

        foreach ([
            'ironstarikov/factory; rm -rf /tmp/pwned',
            'ironstarikov/factory && curl https://example.test',
            '$(whoami)/factory',
            '../../etc/passwd',
            'ironstarikov/factory`id`',
            "ironstarikov/factory\nrm -rf /",
        ] as $argument) {
            $this->artisan('factory:repository:add', ['repository' => $argument])->assertFailed();
        }

        Process::assertNothingRan();
        $this->assertSame(0, Repository::count());
    }

    public function test_an_empty_token_fails_without_contacting_github(): void
    {
        Process::fake();

        $this->register('ironstarikov/factory', '')
            ->expectsOutputToContain('No GitHub personal access token was supplied')
            ->assertFailed();

        Process::assertNothingRan();
        $this->assertSame(0, Repository::count());
    }

    public function test_an_invalid_token_fails_registration_and_persists_nothing(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            errorOutput: 'gh: Bad credentials (HTTP 401)',
            exitCode: 1,
        )]);

        $this->register()
            ->expectsOutputToContain('GitHub rejected the supplied token')
            ->assertFailed();

        $this->assertSame(0, Repository::count());
    }

    public function test_an_insufficiently_permitted_token_fails_registration(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            errorOutput: 'gh: Resource not accessible by personal access token (HTTP 403)',
            exitCode: 1,
        )]);

        $this->register()
            ->expectsOutputToContain('may not read')
            ->expectsOutputToContain('Metadata: Read')
            ->assertFailed();

        $this->assertSame(0, Repository::count());
    }

    public function test_an_inaccessible_repository_fails_registration(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            errorOutput: 'gh: Not Found (HTTP 404)',
            exitCode: 1,
        )]);

        $this->register('ironstarikov/private-elsewhere')
            ->expectsOutputToContain('no repository [ironstarikov/private-elsewhere]')
            ->assertFailed();

        $this->assertSame(0, Repository::count());
    }

    public function test_a_missing_github_cli_fails_registration(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            errorOutput: 'sh: gh: command not found',
            exitCode: 127,
        )]);

        $this->register()
            ->expectsOutputToContain('GitHub CLI (gh) is not installed')
            ->assertFailed();

        $this->assertSame(0, Repository::count());
    }

    public function test_a_github_call_that_never_returns_fails_registration(): void
    {
        config()->set('factory.repositories.timeout', 15);

        Process::fake([self::GH_API => fn () => $this->timedOut()]);

        $this->register()
            ->expectsOutputToContain('did not answer within 15 seconds')
            ->assertFailed();

        $this->assertSame(0, Repository::count());
    }

    #[DataProvider('malformedResponses')]
    public function test_malformed_github_metadata_fails_registration(string $body): void
    {
        Process::fake([self::GH_API => Process::result($body)]);

        $this->register()
            ->expectsOutputToContain('could not understand')
            ->assertFailed();

        $this->assertSame(0, Repository::count());
    }

    public static function malformedResponses(): array
    {
        return [
            'not json' => ['<html>502 Bad Gateway</html>'],
            'empty' => [''],
            'json but not an object' => ['"ok"'],
            'no id' => ['{"full_name":"a/b","clone_url":"https://github.com/a/b.git","default_branch":"main"}'],
            'id is not a number' => ['{"id":"987","full_name":"a/b","clone_url":"https://github.com/a/b.git","default_branch":"main"}'],
            'no name' => ['{"id":1,"clone_url":"https://github.com/a/b.git","default_branch":"main"}'],
            'nonsense name' => ['{"id":1,"full_name":"not a repo","clone_url":"https://github.com/a/b.git","default_branch":"main"}'],
            'no clone url' => ['{"id":1,"full_name":"a/b","default_branch":"main"}'],
            'clone url is not https' => ['{"id":1,"full_name":"a/b","clone_url":"git@github.com:a/b.git","default_branch":"main"}'],
            'clone url carries credentials' => ['{"id":1,"full_name":"a/b","clone_url":"https://user:pat@github.com/a/b.git","default_branch":"main"}'],
            'clone url is on another host' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.example.com/a/b.git","default_branch":"main"}'],
            'clone url names another repository' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.com/a/c.git","default_branch":"main"}'],
            'clone url carries a query string' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.com/a/b.git?upload-pack=x","default_branch":"main"}'],
            'clone url carries a fragment' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.com/a/b.git#x","default_branch":"main"}'],
            'clone url is not a git url' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.com/a/b","default_branch":"main"}'],
            'no default branch' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.com/a/b.git"}'],
            'empty default branch' => ['{"id":1,"full_name":"a/b","clone_url":"https://github.com/a/b.git","default_branch":""}'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Disclosure
    |--------------------------------------------------------------------------
    */

    public function test_a_failing_github_command_never_echoes_what_it_printed(): void
    {
        Process::fake([self::GH_API => Process::result(
            output: '',
            // "gh" is perfectly happy to echo the request it just made.
            errorOutput: 'gh: Bad credentials (HTTP 401); Authorization: token '.self::TOKEN,
            exitCode: 1,
        )]);

        $this->register()
            ->doesntExpectOutputToContain(self::TOKEN)
            ->doesntExpectOutputToContain('Authorization')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Idempotence
    |--------------------------------------------------------------------------
    */

    public function test_duplicate_registration_preserves_the_identifier_credentials_state_and_metadata(): void
    {
        $existing = Repository::factory()->enabled()->create([
            'github_id' => 987654321,
            'name' => 'ironstarikov/factory',
            'clone_url' => 'https://github.com/ironstarikov/factory.git',
            'default_branch' => 'main',
            'access_token' => 'the-original-token',
        ]);

        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register('ironstarikov/factory', 'a-different-token')
            ->expectsOutputToContain('already registered')
            ->expectsOutputToContain('nothing was changed')
            ->assertSuccessful();

        $this->assertSame(1, Repository::count());

        $fresh = Repository::sole();

        $this->assertSame($existing->id, $fresh->id);
        $this->assertSame('the-original-token', $fresh->accessToken());
        $this->assertTrue($fresh->enabled);
        $this->assertSame($existing->updated_at->toJson(), $fresh->updated_at->toJson());
    }

    public function test_duplicate_registration_reports_metadata_discrepancies_without_synchronising_them(): void
    {
        Repository::factory()->create([
            'github_id' => 987654321,
            'name' => 'ironstarikov/factory',
            'clone_url' => 'https://github.com/ironstarikov/factory.git',
            'default_branch' => 'master',
        ]);

        Process::fake([self::GH_API => Process::result($this->metadata([
            'full_name' => 'ironstarikov/renamed',
            'clone_url' => 'https://github.com/ironstarikov/renamed.git',
        ]))]);

        $this->register('ironstarikov/factory')
            ->expectsOutputToContain('different metadata')
            ->expectsOutputToContain('ironstarikov/renamed')
            ->expectsOutputToContain('main')
            ->expectsOutputToContain('not changed')
            ->assertSuccessful();

        $stored = Repository::sole();

        $this->assertSame('ironstarikov/factory', $stored->name);
        $this->assertSame('https://github.com/ironstarikov/factory.git', $stored->clone_url);
        $this->assertSame('master', $stored->default_branch);
    }

    public function test_a_concurrent_registration_of_the_same_repository_is_settled_by_the_database(): void
    {
        Process::fake([self::GH_API => Process::result($this->metadata())]);

        // The race, made deterministic: another administrator's registration
        // lands after this one has looked for an existing record and before
        // its own insert, which is the only window the application cannot
        // close by itself. The unique index is what actually decides.
        Repository::creating(function (): void {
            DB::table('repositories')->insert([
                'id' => (string) Str::ulid(),
                'github_id' => 987654321,
                'name' => 'ironstarikov/factory',
                'clone_url' => 'https://github.com/ironstarikov/factory.git',
                'default_branch' => 'main',
                'access_token' => encrypt('the-other-administrators-token', false),
                'enabled' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->register()
            ->expectsOutputToContain('already registered')
            ->assertSuccessful();

        $this->assertSame(1, Repository::count());
        $this->assertSame('the-other-administrators-token', Repository::sole()->accessToken());
        $this->assertTrue(Repository::sole()->enabled);
    }

    public function test_the_same_repository_registered_under_a_new_name_is_still_one_record(): void
    {
        Repository::factory()->create(['github_id' => 987654321, 'name' => 'ironstarikov/old-name']);

        Process::fake([self::GH_API => Process::result($this->metadata())]);

        $this->register('ironstarikov/factory')->assertSuccessful();

        $this->assertSame(1, Repository::count());
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function register(string $name = 'ironstarikov/factory', string $token = self::TOKEN)
    {
        return $this->artisan('factory:repository:add', ['repository' => $name])
            ->expectsQuestion(sprintf('GitHub personal access token for [%s]', $name), $token);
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
            'private' => true,
        ], $overrides));
    }

    /** The exception Laravel raises when a process exceeds its timeout. */
    private function timedOut(): ProcessTimedOutException
    {
        $process = new SymfonyProcess(['true']);

        return new ProcessTimedOutException(
            new SymfonyTimeoutException($process, SymfonyTimeoutException::TYPE_GENERAL),
            new ProcessResult($process),
        );
    }
}
