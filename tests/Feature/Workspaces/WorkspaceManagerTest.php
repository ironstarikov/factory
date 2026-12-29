<?php

namespace Tests\Feature\Workspaces;

use App\Models\Repository;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Concerns\PreparesGitFixtures;
use Tests\TestCase;

/**
 * The Workspace Manager — acquiring a registered repository's source.
 *
 * Only the two commands that would leave this machine are faked: the GitHub
 * metadata call, and the clone, which is replaced by a real local clone of a
 * real local repository. Everything after that — reference resolution, branch
 * creation, the verification of the result — is genuine Git working on a
 * genuine checkout, which is the only way these assertions mean anything.
 */
class WorkspaceManagerTest extends TestCase
{
    use PreparesGitFixtures, RefreshDatabase;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->prepareGitFixtures();

        $this->repository = Repository::factory()->create([
            'github_id' => 987654321,
            'name' => 'ironstarikov/factory',
            'clone_url' => 'https://github.com/ironstarikov/factory.git',
            'default_branch' => 'main',
        ]);

        $this->fakeGitHubAndClone($this->repository);
    }

    protected function tearDown(): void
    {
        Str::createUlidsNormally();

        $this->discardGitFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace allocation
    |--------------------------------------------------------------------------
    */

    public function test_a_workspace_is_allocated_under_the_configured_root(): void
    {
        $workspace = $this->checkout();

        $this->assertSame($this->workspaceRoot.'/'.$workspace->id, $workspace->path);
        $this->assertSame($workspace->path.'/repository', $workspace->repositoryPath);
        $this->assertDirectoryExists($workspace->path);
        $this->assertDirectoryExists($workspace->repositoryPath.'/.git');
        $this->assertSame($this->repository->id, $workspace->repositoryId);
    }

    public function test_the_workspace_directory_is_private_to_this_identity(): void
    {
        $workspace = $this->checkout();

        $this->assertSame('0700', substr(sprintf('%o', fileperms($workspace->path)), -4));
    }

    public function test_the_workspace_is_named_after_a_generated_ulid_and_nothing_else(): void
    {
        $workspace = $this->checkout();

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $workspace->id);
        $this->assertStringNotContainsString('factory', basename($workspace->path));
        $this->assertStringNotContainsString('main', basename($workspace->path));
    }

    public function test_two_checkouts_of_the_same_repository_are_independent_workspaces(): void
    {
        $first = $this->checkout();
        $second = $this->checkout();

        $this->assertNotSame($first->id, $second->id);
        $this->assertNotSame($first->path, $second->path);
        $this->assertNotSame($first->branch, $second->branch);

        // Each has its own working branch, at the same commit, and neither can
        // see the other's.
        foreach ([[$first, $second], [$second, $first]] as [$own, $other]) {
            $this->assertSame($own->branch, $this->inCheckout($own->repositoryPath, ['rev-parse', '--abbrev-ref', 'HEAD']));
            $this->assertSame($own->commit, $this->inCheckout($own->repositoryPath, ['rev-parse', 'HEAD']));
            $this->assertSame('', $this->inCheckout($own->repositoryPath, ['branch', '--list', $other->branch]));
        }
    }

    public function test_an_existing_workspace_directory_is_never_reused_or_overwritten(): void
    {
        $taken = '01JF8Z4K3M7Q0X9V2T6B5N1C4D';
        Str::createUlidsUsing(fn () => $taken);

        mkdir($this->workspaceRoot.'/'.$taken, 0o700);
        file_put_contents($this->workspaceRoot.'/'.$taken.'/evidence', 'untouched');

        $this->assertFailsWith('already exists');

        $this->assertSame('untouched', file_get_contents($this->workspaceRoot.'/'.$taken.'/evidence'));
    }

    /*
    |--------------------------------------------------------------------------
    | A reserved workspace identity
    |--------------------------------------------------------------------------
    |
    | Factory Request execution reserves a workspace identifier in the same
    | conditional UPDATE that claims the request, before anything external
    | happens, and then asks for a checkout under that identifier. The
    | administrative commands keep generating their own.
    |
    */

    public function test_a_caller_may_supply_a_workspace_identifier_it_has_reserved(): void
    {
        $reserved = (string) Str::ulid();

        $workspace = $this->manager()->checkout($this->repository, 'main', $reserved);

        $this->assertSame($reserved, $workspace->id);
        $this->assertSame($this->workspaceRoot.'/'.$reserved, $workspace->path);
        $this->assertSame('factory/'.$reserved, $workspace->branch);
        $this->assertSame($workspace->branch, $this->inCheckout($workspace->repositoryPath, ['rev-parse', '--abbrev-ref', 'HEAD']));
    }

    public function test_a_reserved_identifier_resolves_to_the_same_place_in_a_later_process(): void
    {
        $reserved = (string) Str::ulid();

        $workspace = $this->manager()->checkout($this->repository, 'main', $reserved);

        // What a separate process has to go on: the identifier alone.
        $this->assertSame($workspace->path, Workspace::pathFor($reserved));
        $this->assertSame($workspace->repositoryPath, Workspace::repositoryPathFor(Workspace::pathFor($reserved)));
    }

    #[DataProvider('unusableWorkspaceIdentifiers')]
    public function test_a_supplied_identifier_that_is_not_a_ulid_is_refused(string $identifier): void
    {
        try {
            $this->manager()->checkout($this->repository, 'main', $identifier);
            $this->fail('A workspace identifier that is not a ULID should have been refused.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('No workspace', $e->getMessage());
        }

        // Nothing was created anywhere, least of all outside the root.
        $this->assertSame([], array_values(array_diff(scandir($this->workspaceRoot), ['.', '..'])));
    }

    public static function unusableWorkspaceIdentifiers(): array
    {
        return [
            'a host path' => ['/etc'],
            'a traversal' => ['../../etc'],
            'a relative path segment' => ['..'],
            'lowercase' => [strtolower('01JF8Z4K3M7Q0X9V2T6B5N1C4D')],
            'too short' => ['01JF8Z4K3M7Q0X9V2T6B5N1C'],
            'not ULID alphabet' => ['01JF8Z4K3M7Q0X9V2T6B5N1CIL'],
            'empty' => [''],
        ];
    }

    /** A reserved identifier never repairs, reuses or overwrites a workspace. */
    public function test_a_reserved_identifier_does_not_reuse_an_existing_workspace(): void
    {
        $reserved = '01JF8Z4K3M7Q0X9V2T6B5N1C4D';

        mkdir($this->workspaceRoot.'/'.$reserved, 0o700);
        file_put_contents($this->workspaceRoot.'/'.$reserved.'/evidence', 'untouched');

        try {
            $this->manager()->checkout($this->repository, 'main', $reserved);
            $this->fail('An existing workspace directory should never be reused.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        $this->assertSame('untouched', file_get_contents($this->workspaceRoot.'/'.$reserved.'/evidence'));
    }

    public function test_an_administrative_checkout_still_generates_its_own_identifier(): void
    {
        $first = $this->checkout();
        $second = $this->checkout();

        $this->assertNotSame($first->id, $second->id);
        $this->assertTrue(Workspace::isWorkspaceId($first->id));
        $this->assertTrue(Workspace::isWorkspaceId($second->id));
    }

    /*
    |--------------------------------------------------------------------------
    | The workspace root belongs to the sysadmin
    |--------------------------------------------------------------------------
    */

    public function test_a_missing_workspace_root_is_refused_and_never_created(): void
    {
        $missing = $this->workspaceRoot.'/not-provisioned';
        config()->set('factory.workspace.root', $missing);

        $this->assertFailsWith('does not exist');

        $this->assertDirectoryDoesNotExist($missing);
    }

    public function test_a_workspace_root_that_is_not_a_directory_is_refused(): void
    {
        $file = $this->workspaceRoot.'/a-file';
        file_put_contents($file, '');
        config()->set('factory.workspace.root', $file);

        $this->assertFailsWith('is not a directory');
    }

    public function test_an_unwritable_workspace_root_is_refused(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('The superuser may write to any directory.');
        }

        chmod($this->workspaceRoot, 0o500);

        try {
            $this->assertFailsWith('is not writable');
        } finally {
            chmod($this->workspaceRoot, 0o700);
        }
    }

    public function test_a_relative_workspace_root_is_refused(): void
    {
        config()->set('factory.workspace.root', 'storage/factory/workspaces');

        $this->assertFailsWith('is not an absolute path');
    }

    /*
    |--------------------------------------------------------------------------
    | Reference resolution
    |--------------------------------------------------------------------------
    */

    public function test_the_registered_default_branch_is_used_when_no_reference_is_given(): void
    {
        $workspace = $this->checkout();

        $this->assertSame('main', $workspace->reference);
        $this->assertSame($this->commits['second'], $workspace->commit);
    }

    public function test_a_different_registered_default_branch_is_honoured(): void
    {
        $this->repository->update(['default_branch' => 'feature/widget']);

        $this->assertSame('feature/widget', $this->checkout()->reference);
    }

    public function test_an_explicit_branch_is_resolved_to_its_commit(): void
    {
        $workspace = $this->checkout('feature/widget');

        $this->assertSame('feature/widget', $workspace->reference);
        $this->assertSame($this->commits['second'], $workspace->commit);
    }

    public function test_an_annotated_tag_is_peeled_to_the_commit_it_tags(): void
    {
        $workspace = $this->checkout('v1.0.0');

        $this->assertSame($this->commits['first'], $workspace->commit);
    }

    public function test_a_full_commit_id_is_accepted(): void
    {
        $workspace = $this->checkout($this->commits['first']);

        $this->assertSame($this->commits['first'], $workspace->commit);
    }

    public function test_every_resolved_commit_is_an_exact_object_name(): void
    {
        foreach ([null, 'feature/widget', 'v1.0.0'] as $reference) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $this->checkout($reference)->commit);
        }
    }

    public function test_a_reference_that_is_both_a_branch_and_a_tag_resolves_when_they_agree(): void
    {
        $this->assertSame($this->commits['first'], $this->checkout('agreed')->commit);
    }

    public function test_a_reference_that_is_both_a_branch_and_a_tag_is_rejected_when_they_disagree(): void
    {
        $this->assertFailsWith('is both a branch and a tag', 'ambiguous');
    }

    public function test_a_reference_that_does_not_exist_is_refused(): void
    {
        $this->assertFailsWith('No branch, tag or commit', 'release/never-cut');
    }

    public function test_an_unknown_reference_does_not_fall_back_to_the_default_branch(): void
    {
        $e = $this->failureFrom('release/never-cut');

        $this->assertStringContainsString('the default branch was deliberately not used', $e->getMessage());
        $this->assertDirectoryDoesNotExist($e->workspacePath.'/repository/.git/refs/heads/factory');
    }

    /*
    |--------------------------------------------------------------------------
    | "HEAD" is not a reference the Factory resolves
    |--------------------------------------------------------------------------
    |
    | A clone records "refs/remotes/origin/HEAD" as a symbolic reference to
    | whichever branch the remote calls default. Resolving an explicit "HEAD"
    | through it would quietly hand back the default branch for a reference
    | that names nothing — the silent fallback reference resolution refuses
    | everywhere else.
    |
    */

    public function test_an_explicit_head_reference_does_not_resolve_through_the_origin_head_alias(): void
    {
        // The alias exists in the clone, so this is a real resolution the
        // Factory has to refuse rather than a name that happens to be absent.
        $e = $this->failureFrom('HEAD');

        $this->assertStringContainsString('No branch, tag or commit [HEAD]', $e->getMessage());
        $this->assertStringContainsString('the default branch was deliberately not used', $e->getMessage());
    }

    public function test_the_origin_head_alias_really_is_present_in_the_clone_that_refused_it(): void
    {
        // Without this, the test above would pass for the wrong reason: a
        // reference that resolves to nothing is refused everywhere, and the
        // behaviour under test is refusing one that *would* have resolved.
        $e = $this->failureFrom('HEAD');

        $this->assertSame(
            'refs/remotes/origin/main',
            $this->inCheckout($e->workspacePath.'/repository', ['symbolic-ref', 'refs/remotes/origin/HEAD']),
        );
    }

    public function test_an_ordinary_branch_still_resolves_through_its_remote_tracking_reference(): void
    {
        $this->assertSame($this->commits['second'], $this->checkout('feature/widget')->commit);
    }

    #[DataProvider('unusableReferences')]
    public function test_a_reference_that_git_must_never_interpret_is_refused(string $reference): void
    {
        $this->assertFailsWith('is not a usable branch name', $reference);
    }

    public static function unusableReferences(): array
    {
        return [
            'an option' => ['--upload-pack=touch /tmp/pwned'],
            'a short option' => ['-x'],
            'a parent expression' => ['main~1'],
            'a peel expression' => ['main^{tree}'],
            'a reflog expression' => ['main@{yesterday}'],
            'a range' => ['main..feature/widget'],
            'a colon' => ['main:README'],
            'a glob' => ['feature/*'],
            'a traversal' => ['../../../etc/passwd'],
            'an absolute path' => ['/etc/passwd'],
            'whitespace' => ['main feature'],
            'a newline' => ["main\nmain"],
            'empty' => [''],
            'a lock' => ['main.lock'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | The working branch
    |--------------------------------------------------------------------------
    */

    public function test_a_working_branch_is_created_at_the_resolved_commit_and_checked_out(): void
    {
        $workspace = $this->checkout('v1.0.0');

        $this->assertSame('factory/'.$workspace->id, $workspace->branch);
        $this->assertSame($workspace->branch, $this->inCheckout($workspace->repositoryPath, ['rev-parse', '--abbrev-ref', 'HEAD']));
        $this->assertSame($this->commits['first'], $this->inCheckout($workspace->repositoryPath, ['rev-parse', 'HEAD']));
    }

    public function test_the_prepared_working_directory_is_clean(): void
    {
        $workspace = $this->checkout();

        $this->assertSame('', $this->inCheckout($workspace->repositoryPath, ['status', '--porcelain']));
    }

    public function test_the_working_branch_tracks_nothing_and_exists_only_locally(): void
    {
        $workspace = $this->checkout();

        $this->assertStringNotContainsString(
            'branch.'.$workspace->branch.'.remote',
            $this->inCheckout($workspace->repositoryPath, ['config', '--list']),
        );
        $this->assertSame('', $this->inCheckout($workspace->repositoryPath, ['branch', '-r', '--list', 'origin/'.$workspace->branch]));
    }

    public function test_the_checkout_keeps_the_canonical_credential_free_origin(): void
    {
        $workspace = $this->checkout();

        $this->assertSame(
            'https://github.com/ironstarikov/factory.git',
            $this->inCheckout($workspace->repositoryPath, ['remote', 'get-url', 'origin']),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Repository identity
    |--------------------------------------------------------------------------
    */

    public function test_a_repository_without_a_credential_is_refused_before_anything_is_allocated(): void
    {
        $this->repository->update(['access_token' => null]);

        $this->assertFailsWith('No credential is stored');
        $this->assertNothingWasAllocated();
    }

    public function test_a_repository_whose_github_id_has_changed_is_refused(): void
    {
        $this->fakeGitHubAndClone($this->repository, ['id' => 111222333]);

        $e = $this->failureFrom();

        $this->assertStringContainsString('now has ID 111222333', $e->getMessage());
        $this->assertStringContainsString('registered here as 987654321', $e->getMessage());
        $this->assertNothingWasAllocated();
    }

    public function test_a_renamed_repository_is_refused_rather_than_resynchronised(): void
    {
        $this->fakeGitHubAndClone($this->repository, [
            'full_name' => 'ironstarikov/renamed',
            'clone_url' => 'https://github.com/ironstarikov/renamed.git',
        ]);

        $e = $this->failureFrom();

        $this->assertStringContainsString('is now called [ironstarikov/renamed]', $e->getMessage());
        $this->assertSame('ironstarikov/factory', $this->repository->fresh()->name);
        $this->assertNothingWasAllocated();

        // Registration is inert for a repository that is already registered,
        // so the recovery it suggests must not be to register it again.
        $this->assertStringContainsString('Registering it again will not repair this', $e->getMessage());
        $this->assertStringNotContainsString('Re-register it', $e->getMessage());
    }

    public function test_re_registering_a_renamed_repository_really_does_not_repair_it(): void
    {
        $this->fakeGitHubAndClone($this->repository, [
            'full_name' => 'ironstarikov/renamed',
            'clone_url' => 'https://github.com/ironstarikov/renamed.git',
        ]);

        // The recovery the message used to suggest, carried out: the stored
        // record is unchanged afterwards, which is why the message changed.
        $this->artisan('factory:repository:add', ['repository' => 'ironstarikov/renamed'])
            ->expectsQuestion(
                'GitHub personal access token for [ironstarikov/renamed]',
                'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789',
            )
            ->expectsOutputToContain('already registered; nothing was changed');

        $this->assertSame('ironstarikov/factory', $this->repository->fresh()->name);
        $this->assertStringContainsString('is now called [ironstarikov/renamed]', $this->failureFrom()->getMessage());
    }

    #[DataProvider('unsafeCloneUrls')]
    public function test_an_unsafe_registered_clone_url_is_refused_without_contacting_github(string $url): void
    {
        $this->repository->update(['clone_url' => $url]);

        $e = $this->failureFrom();

        $this->assertStringContainsString('is not the canonical credential-free HTTPS GitHub URL', $e->getMessage());
        $this->assertNothingWasAllocated();

        // The refusal is free: no credential was spent finding it out.
        Process::assertNothingRan();
    }

    public static function unsafeCloneUrls(): array
    {
        return [
            'another host' => ['https://github.example.com/ironstarikov/factory.git'],
            'a look-alike host' => ['https://github.com.evil.test/ironstarikov/factory.git'],
            'embedded credentials' => ['https://x-access-token:ghp_secret@github.com/ironstarikov/factory.git'],
            'ssh' => ['git@github.com:ironstarikov/factory.git'],
            'the git protocol' => ['git://github.com/ironstarikov/factory.git'],
            'plain http' => ['http://github.com/ironstarikov/factory.git'],
            'a file url' => ['file:///tmp/factory.git'],
            'a query string' => ['https://github.com/ironstarikov/factory.git?upload-pack=evil'],
            'a fragment' => ['https://github.com/ironstarikov/factory.git#x'],
            'another repository' => ['https://github.com/ironstarikov/other.git'],
            'a traversal' => ['https://github.com/ironstarikov/../other.git'],
            'nothing at all' => [''],
        ];
    }

    public function test_a_github_identity_check_that_cannot_be_made_is_refused(): void
    {
        Process::fake(["'gh' 'api' *" => Process::result(output: '', errorOutput: 'gh: HTTP 401 Bad credentials', exitCode: 1)]);

        $e = $this->failureFrom();

        $this->assertStringContainsString('could not be confirmed with GitHub', $e->getMessage());
        $this->assertStringContainsString('GitHub rejected the supplied token', $e->getMessage());
        $this->assertNothingWasAllocated();
    }

    /*
    |--------------------------------------------------------------------------
    | Registered versus enabled
    |--------------------------------------------------------------------------
    */

    public function test_a_registered_but_disabled_repository_can_be_acquired(): void
    {
        $this->assertFalse($this->repository->enabled);

        $this->assertNotNull($this->checkout()->commit);

        $this->assertFalse($this->repository->fresh()->enabled);
    }

    public function test_a_successful_acquisition_does_not_enable_the_repository(): void
    {
        $this->checkout();

        $this->assertFalse($this->repository->fresh()->enabled);
    }

    /*
    |--------------------------------------------------------------------------
    | Failure handling
    |--------------------------------------------------------------------------
    */

    public function test_a_rejected_credential_fails_the_clone_with_an_authentication_error(): void
    {
        $this->fakeFailingClone($this->repository, "remote: Invalid username or password.\nfatal: Authentication failed for 'https://github.com/ironstarikov/factory.git/'");

        $e = $this->failureFrom();

        $this->assertStringContainsString('GitHub rejected the registered credential', $e->getMessage());
        $this->assertStringContainsString('Contents: Read', $e->getMessage());
    }

    public function test_a_clone_that_fails_for_another_reason_is_reported_as_a_clone_failure(): void
    {
        $this->fakeFailingClone($this->repository, 'fatal: unable to access: Could not resolve host: github.com');

        $this->assertStringContainsString('could not be cloned', $this->failureFrom()->getMessage());
    }

    public function test_a_clone_that_never_finishes_is_reported_as_a_timeout(): void
    {
        config()->set('factory.git.timeout', 42);

        Process::fake(["*'clone'*" => fn () => $this->timedOut()]);

        $e = $this->failureFrom();

        $this->assertStringContainsString('did not finish within 42 seconds', $e->getMessage());
        $this->assertStringContainsString('FACTORY_GIT_TIMEOUT', $e->getMessage());
    }

    public function test_a_failed_workspace_is_preserved_and_reported(): void
    {
        $this->fakeFailingClone($this->repository, 'fatal: unable to access');

        $e = $this->failureFrom();

        $this->assertNotNull($e->workspaceId);
        $this->assertSame($this->workspaceRoot.'/'.$e->workspaceId, $e->workspacePath);
        $this->assertDirectoryExists($e->workspacePath);
    }

    public function test_a_failure_does_not_touch_other_workspaces(): void
    {
        $existing = $this->checkout();

        $this->fakeFailingClone($this->repository, 'fatal: unable to access');
        $this->failureFrom();

        $this->assertDirectoryExists($existing->repositoryPath.'/.git');
        $this->assertSame($existing->commit, $this->inCheckout($existing->repositoryPath, ['rev-parse', 'HEAD']));
    }

    public function test_a_failure_never_returns_a_workspace(): void
    {
        $this->fakeFailingClone($this->repository, 'fatal: unable to access');

        $this->expectException(WorkspaceException::class);

        $this->manager()->checkout($this->repository);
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

    private function checkout(?string $reference = null): Workspace
    {
        return $this->manager()->checkout($this->repository, $reference);
    }

    /** The failure a checkout produced, for inspection. */
    private function failureFrom(?string $reference = null): WorkspaceException
    {
        try {
            $this->manager()->checkout($this->repository, $reference);
        } catch (WorkspaceException $e) {
            return $e;
        }

        $this->fail('The checkout was expected to fail.');
    }

    private function assertFailsWith(string $expected, ?string $reference = null): void
    {
        $this->assertStringContainsString($expected, $this->failureFrom($reference)->getMessage());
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

    private function assertNothingWasAllocated(): void
    {
        $this->assertSame([], array_values(array_diff(scandir($this->workspaceRoot) ?: [], ['.', '..'])));
    }
}
