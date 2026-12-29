<?php

namespace Tests\Feature\Verification;

use App\Models\Repository;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Concerns\PreparesGitFixtures;
use Tests\Concerns\PreparesRemoteBranchFixtures;
use Tests\TestCase;

/**
 * Publishing, verifying and removing the Factory's own working branch.
 *
 * These are the three remote operations repository verification adds to the
 * Workspace Manager, and they are tested here directly rather than through the
 * verification command because what matters is the guarantees at the edges: a
 * remote branch that already exists, a remote branch that moved under the
 * Factory, a branch that is not the Factory's to touch.
 *
 * The remote is the fixture repository and the pushes are real, so the
 * conditional ref updates under test are Git's own leases rather than a
 * test author's idea of them.
 */
class BranchPublishingTest extends TestCase
{
    use PreparesGitFixtures, PreparesRemoteBranchFixtures, RefreshDatabase;

    private const TOKEN = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789';

    private Repository $repository;

    private WorkspaceManager $workspaces;

    private Workspace $workspace;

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
            'access_token' => self::TOKEN,
        ]);

        $this->fakeRemoteOperations();
        $this->fakeGitHubAndClone($this->repository);

        $this->workspaces = app(WorkspaceManager::class);
        $this->workspace = $this->workspaces->checkout($this->repository);
    }

    protected function tearDown(): void
    {
        $this->discardGitFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing
    |--------------------------------------------------------------------------
    */

    public function test_the_working_branch_is_created_on_the_remote_at_the_source_commit(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);

        $this->assertSame($this->workspace->commit, $this->remoteBranch($this->workspace->branch));
        $this->assertSame($this->workspace->commit, $this->workspaces->confirmPublished($this->repository, $this->workspace));
    }

    public function test_publishing_creates_no_commit_and_changes_no_file(): void
    {
        $before = $this->inCheckout($this->workspace->repositoryPath, ['rev-parse', 'HEAD']);

        $this->workspaces->publish($this->repository, $this->workspace);

        $this->assertSame($before, $this->inCheckout($this->workspace->repositoryPath, ['rev-parse', 'HEAD']));
        $this->assertSame('', $this->inCheckout($this->workspace->repositoryPath, ['status', '--porcelain']));
    }

    public function test_an_existing_remote_branch_of_the_same_name_is_never_overwritten(): void
    {
        // The remote already has a branch of that name, pointing elsewhere.
        $this->inCheckout($this->origin, ['branch', $this->workspace->branch, 'main~1']);

        try {
            $this->workspaces->publish($this->repository, $this->workspace);
            $this->fail('Publishing over an existing remote branch should have been refused.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('refused to create the remote branch', $e->getMessage());
        }

        // Left exactly as it was: not fast-forwarded, not forced.
        $this->assertSame($this->commits['first'], $this->remoteBranch($this->workspace->branch));
    }

    public function test_a_remote_branch_already_at_the_identical_commit_is_not_mistaken_for_ours(): void
    {
        // The case a lease alone cannot catch: Git reports a successful,
        // "up to date" push and updates no ref at all, so a zero exit code
        // would otherwise read as "the Factory created this branch".
        $this->inCheckout($this->origin, ['branch', $this->workspace->branch, 'main']);

        $this->assertSame($this->workspace->commit, $this->remoteBranch($this->workspace->branch));

        try {
            $this->workspaces->publish($this->repository, $this->workspace);
            $this->fail('A pre-existing remote branch at the identical commit should not have been claimed.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('did not create it', $e->getMessage());
            $this->assertStringContainsString($this->workspace->branch, $e->getMessage());
        }

        // Still there, untouched: a branch the Factory did not create is never
        // claimed and never deleted.
        $this->assertSame($this->workspace->commit, $this->remoteBranch($this->workspace->branch));
    }

    public function test_the_push_result_is_read_for_positive_confirmation_of_a_creation(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);

        $push = $this->remoteInvocationsContaining("'push'")[0];

        // The machine-readable result is what ownership is established from.
        $this->assertContains('--porcelain', $push['arguments']);
        $this->assertContains('--atomic', $push['arguments']);
    }

    public function test_an_unreadable_push_result_is_treated_conservatively(): void
    {
        // A successful exit code whose result says nothing about this ref.
        Process::fake(["*'push'*" => Process::result("To github.com\nDone\n")]);

        try {
            $this->workspaces->publish($this->repository, $this->workspace);
            $this->fail('An unreadable push result should not have established publishing.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('did not complete cleanly', $e->getMessage());
            $this->assertStringContainsString($this->workspace->commit, $e->getMessage());
        }
    }

    public function test_a_pre_existing_branch_at_the_identical_commit_is_never_deleted(): void
    {
        $this->inCheckout($this->origin, ['branch', $this->workspace->branch, 'main']);

        try {
            $this->workspaces->publish($this->repository, $this->workspace);
        } catch (WorkspaceException) {
            // The refusal itself is asserted above.
        }

        // Publishing failed, so nothing may reach deletion. Asserted by
        // command rather than by outcome: no deletion was even attempted.
        $this->assertSame([], $this->remoteInvocationsContaining("':refs/heads/"));
        $this->assertSame($this->workspace->commit, $this->remoteBranch($this->workspace->branch));
    }

    public function test_no_other_branch_is_pushed(): void
    {
        $before = $this->remoteBranches();

        $this->workspaces->publish($this->repository, $this->workspace);

        $after = $this->remoteBranches();

        $this->assertSame([$this->workspace->branch], array_values(array_diff($after, $before)));
        $this->assertSame($before, array_values(array_diff($after, [$this->workspace->branch])));
        $this->assertSame($this->commits['second'], $this->remoteBranch('main'));
    }

    public function test_only_a_workspace_own_factory_branch_may_be_published(): void
    {
        $foreign = new Workspace(
            id: $this->workspace->id,
            repositoryId: $this->repository->id,
            path: $this->workspace->path,
            repositoryPath: $this->workspace->repositoryPath,
            reference: 'main',
            commit: $this->workspace->commit,
            // Not a branch this Factory generated: a caller's own name.
            branch: 'main',
        );

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('is not one');

        $this->workspaces->publish($this->repository, $foreign);
    }

    public function test_a_branch_that_has_moved_locally_is_not_published(): void
    {
        $this->inCheckout($this->workspace->repositoryPath, ['reset', '--hard', '--quiet', 'HEAD~1']);

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('no longer points at the commit');

        $this->workspaces->publish($this->repository, $this->workspace);
    }

    public function test_the_credential_travels_only_in_the_environment(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);

        $push = $this->remoteInvocationsContaining("'push'")[0];

        $this->assertSame(self::TOKEN, $push['environment']['GH_TOKEN'] ?? null);
        $this->assertStringNotContainsString(self::TOKEN, $push['command']);
        $this->assertFalse($push['environment']['GITHUB_TOKEN'] ?? false);
    }

    public function test_the_destination_is_the_registered_clone_url_and_not_the_checkouts_own_remote(): void
    {
        // A checkout is a directory a repository's own development environment
        // can write to, so "origin" is not where a credential may be sent.
        $this->inCheckout($this->workspace->repositoryPath, ['remote', 'set-url', 'origin', 'https://example.test/elsewhere.git']);

        $this->workspaces->publish($this->repository, $this->workspace);

        foreach ($this->remoteInvocations as $invocation) {
            $this->assertContains($this->repository->clone_url, $invocation['arguments']);
            $this->assertNotContains('origin', $invocation['arguments']);
            $this->assertNotContains('https://example.test/elsewhere.git', $invocation['arguments']);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Verifying what was published
    |--------------------------------------------------------------------------
    */

    public function test_a_remote_branch_at_another_commit_is_refused_and_left_alone(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);

        // Something else writes to the branch between the push and the check.
        $this->inCheckout($this->origin, ['branch', '--force', $this->workspace->branch, 'main~1']);

        try {
            $this->workspaces->confirmPublished($this->repository, $this->workspace);
            $this->fail('A remote branch at a different commit should not have verified.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('points at', $e->getMessage());
        }

        $this->assertSame($this->commits['first'], $this->remoteBranch($this->workspace->branch));
    }

    /*
    |--------------------------------------------------------------------------
    | Removing it again
    |--------------------------------------------------------------------------
    */

    public function test_the_temporary_branch_is_deleted_and_its_removal_confirmed(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);
        $this->workspaces->unpublish($this->repository, $this->workspace, $this->workspace->commit);

        $this->assertNull($this->remoteBranch($this->workspace->branch));

        // Confirming again is safe, and is what cleanup does.
        $this->workspaces->confirmUnpublished($this->repository, $this->workspace, $this->workspace->commit);
    }

    public function test_deletion_is_refused_when_the_remote_branch_has_moved(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);

        $this->inCheckout($this->origin, ['branch', '--force', $this->workspace->branch, 'main~1']);

        try {
            $this->workspaces->unpublish($this->repository, $this->workspace, $this->workspace->commit);
            $this->fail('Deleting a moved remote branch should have been refused.');
        } catch (WorkspaceException $e) {
            $this->assertStringContainsString('no longer points at the commit', $e->getMessage());
            $this->assertStringContainsString($this->workspace->branch, $e->getMessage());
        }

        // Not deleted: the Factory cannot prove this branch is still its own.
        $this->assertSame($this->commits['first'], $this->remoteBranch($this->workspace->branch));
    }

    public function test_deletion_names_exactly_one_ref_and_leases_the_published_commit(): void
    {
        $this->workspaces->publish($this->repository, $this->workspace);
        $this->workspaces->unpublish($this->repository, $this->workspace, $this->workspace->commit);

        $ref = 'refs/heads/'.$this->workspace->branch;
        $deletion = $this->remoteInvocationsContaining("':".$ref."'")[0];

        $this->assertContains('--force-with-lease='.$ref.':'.$this->workspace->commit, $deletion['arguments']);
        $this->assertContains(':'.$ref, $deletion['arguments']);
        $this->assertNotContains('--delete', $deletion['arguments']);
    }

    public function test_unrelated_remote_branches_survive_the_whole_sequence(): void
    {
        $before = $this->remoteBranches();

        $this->workspaces->publish($this->repository, $this->workspace);
        $this->workspaces->unpublish($this->repository, $this->workspace, $this->workspace->commit);

        $this->assertSame($before, $this->remoteBranches());
    }

    /*
    |--------------------------------------------------------------------------
    | Removing the workspace
    |--------------------------------------------------------------------------
    */

    public function test_a_workspace_is_removed_in_full(): void
    {
        $path = $this->workspace->path;

        $this->workspaces->discard($this->workspace);

        $this->assertDirectoryDoesNotExist($path);
    }

    public function test_removal_never_reaches_beyond_the_one_workspace(): void
    {
        $neighbour = $this->workspaceRoot.'/'.Str::ulid();
        mkdir($neighbour.'/repository', 0o700, true);
        file_put_contents($neighbour.'/repository/keep.txt', 'keep');

        $this->workspaces->discard($this->workspace);

        $this->assertFileExists($neighbour.'/repository/keep.txt');
        $this->assertDirectoryExists($this->workspaceRoot);
        $this->assertDirectoryExists($this->origin);
    }

    public function test_a_symbolic_link_inside_a_workspace_is_unlinked_and_not_followed(): void
    {
        $outside = $this->origin.'/.git/HEAD';
        symlink($outside, $this->workspace->repositoryPath.'/escape');

        $this->workspaces->discard($this->workspace);

        $this->assertDirectoryDoesNotExist($this->workspace->path);
        $this->assertFileExists($outside);
    }

    public function test_an_unknown_workspace_is_refused(): void
    {
        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('No workspace');

        $this->workspaces->discard('not-a-workspace-id');
    }
}
