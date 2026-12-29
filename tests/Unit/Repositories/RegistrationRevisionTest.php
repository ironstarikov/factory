<?php

namespace Tests\Unit\Repositories;

use App\Models\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The registration revision: the registry's only concurrency control.
 *
 * Every administrative write to a repository is conditional on the revision it
 * read and increments that revision in the same statement. These tests are
 * about the two things that follow from it: an administrative decision cannot
 * be silently overwritten, and a change that alters no column is still a
 * change.
 *
 * The second is why a timestamp cannot do this job. The schema stores
 * "updated_at" to the second, so two changes inside one second are
 * indistinguishable; and disabling an already-disabled repository changes
 * nothing a comparison could see, while still being a decision a verification
 * in flight must respect.
 */
class RegistrationRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_registration_starts_at_a_known_revision(): void
    {
        $this->assertSame(1, Repository::factory()->create()->revision);
    }

    public function test_an_administrative_change_increments_the_revision(): void
    {
        $repository = Repository::factory()->create();

        $this->assertTrue($repository->applyAdministrativeChange(['enabled' => true]));

        $this->assertSame(2, $repository->revision);
        $this->assertTrue($repository->fresh()->enabled);
    }

    public function test_a_change_that_alters_no_column_still_moves_the_revision(): void
    {
        $repository = Repository::factory()->create(['enabled' => false]);

        // Disabling an already-disabled repository: no column changes, and the
        // decision still has to invalidate anything that was preparing to
        // enable it.
        $this->assertTrue($repository->applyAdministrativeChange(['enabled' => false]));

        $this->assertSame(2, $repository->revision);
    }

    public function test_a_stale_writer_cannot_overwrite_a_newer_decision(): void
    {
        $repository = Repository::factory()->create();
        $stale = (int) $repository->revision;

        // Somebody else gets there first.
        Repository::query()->whereKey($repository->id)->first()->applyAdministrativeChange(['enabled' => true]);

        $applied = $repository->applyAdministrativeChange(['enabled' => false], $stale);

        $this->assertFalse($applied);
        // The most recent administrative decision stands, and the model is
        // made to agree with the database rather than with what was attempted.
        $this->assertTrue($repository->fresh()->enabled);
        $this->assertTrue($repository->enabled);
        $this->assertSame(2, $repository->revision);
    }

    public function test_two_credential_replacements_within_the_same_second_cannot_lose_one_another(): void
    {
        // Frozen time: both writes carry the identical "updated_at", which is
        // exactly the case a timestamp comparison cannot tell apart.
        Carbon::setTestNow('2026-12-29 12:00:00');

        $repository = Repository::factory()->create(['access_token' => 'github_pat_original']);

        $first = Repository::query()->whereKey($repository->id)->first();
        $second = Repository::query()->whereKey($repository->id)->first();

        $this->assertTrue($first->applyAdministrativeChange(['access_token' => 'github_pat_first']));
        $this->assertFalse($second->applyAdministrativeChange(['access_token' => 'github_pat_second']));

        $stored = $repository->fresh();

        $this->assertSame('github_pat_first', $stored->accessToken());
        $this->assertSame(
            $stored->getRawOriginal('updated_at'),
            $first->getRawOriginal('updated_at'),
            'The two writes are indistinguishable by timestamp, which is the point.',
        );

        Carbon::setTestNow();
    }

    public function test_a_replaced_credential_is_stored_encrypted(): void
    {
        $repository = Repository::factory()->create();

        $repository->applyAdministrativeChange(['access_token' => 'github_pat_replacement']);

        // Written through the model's casts, not past them: a query builder
        // update would have stored the token verbatim.
        $this->assertSame('github_pat_replacement', $repository->fresh()->accessToken());
        $this->assertNotSame(
            'github_pat_replacement',
            DB::table('repositories')->where('id', $repository->id)->value('access_token'),
        );
    }

    public function test_an_identity_guard_refuses_a_change_against_moved_metadata(): void
    {
        $repository = Repository::factory()->create(['name' => 'ironstarikov/factory']);

        $applied = $repository->applyAdministrativeChange(
            ['verified_commit' => str_repeat('a', 40)],
            null,
            ['name' => 'someone/else'],
        );

        $this->assertFalse($applied);
        $this->assertNull($repository->fresh()->verified_commit);
    }
}
