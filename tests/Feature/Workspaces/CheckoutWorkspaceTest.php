<?php

namespace Tests\Feature\Workspaces;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\PreparesGitFixtures;
use Tests\TestCase;

/**
 * php artisan factory:workspace:checkout — the administrative smoke test.
 *
 * The command is a thin shell over the Workspace Manager, so what is asserted
 * here is the shell: what an operator is told on success, what they are told on
 * failure, what the exit code is, and that neither case ever shows them a
 * credential.
 */
class CheckoutWorkspaceTest extends TestCase
{
    use PreparesGitFixtures, RefreshDatabase;

    private const TOKEN = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789';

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
            'access_token' => self::TOKEN,
        ]);

        $this->fakeGitHubAndClone($this->repository);
    }

    protected function tearDown(): void
    {
        $this->discardGitFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Success
    |--------------------------------------------------------------------------
    */

    public function test_it_reports_everything_an_operator_needs_to_find_the_checkout(): void
    {
        $this->checkout()
            ->expectsOutputToContain('ironstarikov/factory')
            ->expectsOutputToContain($this->workspaceRoot)
            ->expectsOutputToContain('main')
            ->expectsOutputToContain($this->commits['second'])
            ->expectsOutputToContain('factory/')
            ->assertSuccessful();
    }

    public function test_an_explicit_reference_is_reported_as_requested_and_as_resolved(): void
    {
        $this->checkout('v1.0.0')
            ->expectsOutputToContain('v1.0.0')
            ->expectsOutputToContain($this->commits['first'])
            ->assertSuccessful();
    }

    public function test_the_workspace_it_reports_is_the_one_on_disk(): void
    {
        $this->checkout()->assertSuccessful();

        $workspaces = array_values(array_diff(scandir($this->workspaceRoot), ['.', '..']));

        $this->assertCount(1, $workspaces);
        $this->assertSame(
            'factory/'.$workspaces[0],
            $this->inCheckout($this->workspaceRoot.'/'.$workspaces[0].'/repository', ['rev-parse', '--abbrev-ref', 'HEAD']),
        );
    }

    public function test_it_says_that_a_checkout_is_not_a_prepared_development_environment(): void
    {
        $this->checkout()
            ->expectsOutputToContain('not a prepared development environment')
            ->assertSuccessful();
    }

    public function test_it_works_for_a_registered_but_disabled_repository_and_says_so(): void
    {
        $this->checkout()
            ->expectsOutputToContain('registered but not enabled')
            ->assertSuccessful();

        $this->assertFalse($this->repository->fresh()->enabled);
    }

    public function test_an_enabled_repository_is_not_warned_about(): void
    {
        $this->repository->update(['enabled' => true]);

        $this->checkout()
            ->doesntExpectOutputToContain('registered but not enabled')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    public function test_an_unknown_repository_identifier_fails(): void
    {
        $this->artisan('factory:workspace:checkout', ['repository' => '01JF8Z4K3M7Q0X9V2T6B5N1C4D'])
            ->expectsOutputToContain('No repository is registered with the internal identifier')
            ->assertFailed();

        $this->assertSame([], array_values(array_diff(scandir($this->workspaceRoot), ['.', '..'])));
    }

    public function test_an_unknown_reference_fails_with_an_explanation(): void
    {
        $this->checkout('release/never-cut')
            ->expectsOutputToContain('No branch, tag or commit')
            ->assertFailed();
    }

    public function test_a_failed_checkout_reports_where_the_workspace_was_left(): void
    {
        $this->fakeFailingClone($this->repository, 'fatal: unable to access');

        $this->checkout()
            ->expectsOutputToContain('could not be cloned')
            ->expectsOutputToContain($this->workspaceRoot)
            ->expectsOutputToContain('kept as it is, for inspection')
            ->assertFailed();

        // Preserved, not cleaned up: the operator decides when it goes.
        $this->assertCount(1, array_diff(scandir($this->workspaceRoot), ['.', '..']));
    }

    public function test_a_failure_before_allocation_reports_no_workspace(): void
    {
        $this->repository->update(['access_token' => null]);

        $this->checkout()
            ->expectsOutputToContain('No credential is stored')
            ->doesntExpectOutputToContain('kept as it is')
            ->assertFailed();
    }

    public function test_no_credential_is_ever_displayed(): void
    {
        $this->fakeFailingClone($this->repository, 'fatal: Authentication failed. Authorization: Bearer '.self::TOKEN);

        $this->artisan('factory:workspace:checkout', ['repository' => $this->repository->id])
            ->doesntExpectOutputToContain(self::TOKEN)
            ->doesntExpectOutputToContain('github_pat_')
            ->assertFailed();
    }

    public function test_no_credential_is_written_into_the_workspace(): void
    {
        $this->checkout()->assertSuccessful();

        exec('grep -rl '.escapeshellarg(self::TOKEN).' '.escapeshellarg($this->workspaceRoot).' 2>/dev/null', $hits);

        $this->assertSame([], $hits);

        $workspace = array_values(array_diff(scandir($this->workspaceRoot), ['.', '..']))[0];
        $config = (string) file_get_contents($this->workspaceRoot.'/'.$workspace.'/repository/.git/config');

        $this->assertStringContainsString('https://github.com/ironstarikov/factory.git', $config);
        $this->assertStringNotContainsString('github_pat_', $config);
        $this->assertStringNotContainsString('credential', $config);
    }

    private function checkout(?string $reference = null)
    {
        return $this->artisan('factory:workspace:checkout', array_filter([
            'repository' => $this->repository->id,
            '--ref' => $reference,
        ], fn ($value) => $value !== null));
    }
}
