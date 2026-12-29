<?php

namespace Tests\Feature\Repositories;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * php artisan factory:repository:list — reading the registry.
 *
 * Listing is local, and these tests enforce that: no process may run and no
 * HTTP request may be made, so an operator can read the registry on a host
 * with no GitHub CLI, no network, and nothing but the database.
 */
class ListRepositoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Process::preventStrayProcesses();
        Http::preventStrayRequests();
    }

    public function test_an_empty_registry_is_reported_gracefully(): void
    {
        $this->artisan('factory:repository:list')
            ->expectsOutputToContain('No repositories are registered')
            ->expectsOutputToContain('factory:repository:add')
            ->assertSuccessful();
    }

    public function test_the_registry_is_listed_from_persisted_data_alone(): void
    {
        $repository = Repository::factory()->create([
            'name' => 'ironstarikov/factory',
            'default_branch' => 'main',
            'enabled' => false,
        ]);

        $this->artisan('factory:repository:list')
            ->expectsOutputToContain($repository->id)
            ->expectsOutputToContain('ironstarikov/factory')
            ->expectsOutputToContain('main')
            ->expectsOutputToContain('configured')
            ->expectsOutputToContain('disabled')
            ->expectsOutputToContain($repository->created_at->toDateString())
            ->assertSuccessful();

        Process::assertNothingRan();
    }

    public function test_the_enabled_state_is_shown_for_each_repository(): void
    {
        Repository::factory()->enabled()->create(['name' => 'ironstarikov/enabled']);
        Repository::factory()->create(['name' => 'ironstarikov/pending']);

        $this->artisan('factory:repository:list')
            ->expectsOutputToContain('enabled')
            ->expectsOutputToContain('disabled')
            ->assertSuccessful();
    }

    public function test_verification_metadata_is_listed_from_persisted_data_alone(): void
    {
        Repository::factory()->enabled()->verified()->create(['name' => 'ironstarikov/factory']);

        $this->artisan('factory:repository:list')
            ->expectsOutputToContain('Verified')
            ->expectsOutputToContain('2026-12-01 09:00:00')
            // The commit, abbreviated the way Git abbreviates an object name.
            ->expectsOutputToContain('a1b2c3d4e5f6')
            ->assertSuccessful();

        Process::assertNothingRan();
    }

    public function test_a_repository_that_has_never_been_verified_says_so(): void
    {
        Repository::factory()->create(['name' => 'ironstarikov/pending']);

        $this->artisan('factory:repository:list')
            ->expectsOutputToContain('never')
            ->assertSuccessful();

        // Listing never re-verifies: that would cost a clone, a push and a
        // container build to print a table.
        Process::assertNothingRan();
    }

    public function test_a_repository_without_a_stored_credential_is_reported_as_such(): void
    {
        Repository::factory()->withoutCredentials()->create(['name' => 'ironstarikov/no-token']);

        $this->artisan('factory:repository:list')
            ->expectsOutputToContain('missing')
            ->assertSuccessful();
    }

    public function test_nothing_about_a_credential_is_ever_printed(): void
    {
        $token = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ';

        Repository::factory()->create([
            'name' => 'ironstarikov/factory',
            'access_token' => $token,
        ]);

        $this->artisan('factory:repository:list')
            ->doesntExpectOutputToContain($token)
            ->doesntExpectOutputToContain('github_pat_')
            // Not a prefix, not a suffix, not a fingerprint: a token hint is
            // still a token hint.
            ->doesntExpectOutputToContain(substr($token, 0, 12))
            ->doesntExpectOutputToContain(substr($token, -8))
            ->assertSuccessful();
    }
}
