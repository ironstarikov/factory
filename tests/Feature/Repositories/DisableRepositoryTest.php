<?php

namespace Tests\Feature\Repositories;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * php artisan factory:repository:disable — withdrawing a repository.
 *
 * Disabling is local, reversible and destroys nothing. These tests enforce all
 * three: no process may run, nothing about the registration but the flag may
 * change, and repeating the command must be safe.
 */
class DisableRepositoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Process::preventStrayProcesses();
        Http::preventStrayRequests();
    }

    public function test_an_enabled_repository_is_disabled(): void
    {
        $repository = Repository::factory()->enabled()->create(['name' => 'ironstarikov/factory']);

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->expectsOutputToContain('Disabled [ironstarikov/factory]')
            ->assertSuccessful();

        $this->assertFalse($repository->fresh()->enabled);
        Process::assertNothingRan();
    }

    public function test_disabling_is_safe_to_repeat(): void
    {
        $repository = Repository::factory()->enabled()->create();

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])->assertSuccessful();

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->expectsOutputToContain('was already disabled')
            ->assertSuccessful();

        $this->assertFalse($repository->fresh()->enabled);
    }

    public function test_a_repository_that_was_never_enabled_can_be_disabled(): void
    {
        $repository = Repository::factory()->create();

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->expectsOutputToContain('already disabled')
            ->assertSuccessful();
    }

    public function test_disabling_moves_the_registration_revision_even_when_nothing_changes(): void
    {
        $repository = Repository::factory()->create(['enabled' => false]);
        $before = (int) $repository->revision;

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->expectsOutputToContain('already disabled')
            ->expectsOutputToContain('will refuse to record its result')
            ->assertSuccessful();

        // No column changed, and a verification that was preparing to enable
        // this repository must still be invalidated by the decision.
        $this->assertSame($before + 1, (int) $repository->fresh()->revision);
    }

    public function test_the_identity_credential_and_verification_history_are_preserved(): void
    {
        $repository = Repository::factory()->enabled()->verified()->create([
            'name' => 'ironstarikov/factory',
        ]);

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->expectsOutputToContain('kept')
            ->assertSuccessful();

        $disabled = $repository->fresh();

        $this->assertSame($repository->github_id, $disabled->github_id);
        $this->assertSame('ironstarikov/factory', $disabled->name);
        $this->assertSame($repository->clone_url, $disabled->clone_url);
        $this->assertTrue($disabled->hasCredentials());
        $this->assertSame($repository->accessToken(), $disabled->accessToken());
        $this->assertSame('a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', $disabled->verified_commit);
        $this->assertSame('2026-12-01 09:00:00', $disabled->verified_at->toDateTimeString());
    }

    public function test_it_says_that_nothing_running_was_stopped(): void
    {
        $repository = Repository::factory()->enabled()->create();

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->expectsOutputToContain('Nothing was revoked, deleted or stopped')
            ->assertSuccessful();
    }

    public function test_nothing_about_a_credential_is_printed(): void
    {
        $token = 'github_pat_11ABCDEFG0aBcDeFgHiJkLmNoPqRsTuVwXyZ';

        $repository = Repository::factory()->enabled()->create(['access_token' => $token]);

        $this->artisan('factory:repository:disable', ['repository' => $repository->id])
            ->doesntExpectOutputToContain($token)
            ->doesntExpectOutputToContain('github_pat_')
            ->assertSuccessful();
    }

    public function test_an_unknown_repository_is_refused(): void
    {
        $this->artisan('factory:repository:disable', ['repository' => '01MAZPFKT4FEW8ZXVEYGJMPCSD'])
            ->expectsOutputToContain('No repository is registered')
            ->assertFailed();
    }
}
