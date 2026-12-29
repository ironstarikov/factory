<?php

namespace Tests\Unit\Repositories;

use App\Models\Repository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Repository model: identity, credential storage and disclosure.
 */
class RepositoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_github_identifier_is_unique_in_the_database(): void
    {
        Repository::factory()->create(['github_id' => 987654321]);

        // Two administrators registering the same repository at the same time
        // race here. The database decides, not the application.
        $this->expectException(UniqueConstraintViolationException::class);

        Repository::factory()->create(['github_id' => 987654321, 'name' => 'someone/else']);
    }

    public function test_a_repository_is_disabled_unless_it_is_explicitly_enabled(): void
    {
        $repository = Repository::create([
            'github_id' => 42,
            'name' => 'ironstarikov/factory',
            'clone_url' => 'https://github.com/ironstarikov/factory.git',
            'default_branch' => 'main',
            'access_token' => 'a-token',
        ]);

        $this->assertFalse($repository->fresh()->enabled);
    }

    public function test_the_access_token_is_encrypted_at_rest_and_decrypted_through_eloquent(): void
    {
        $repository = Repository::factory()->create(['access_token' => 'github_pat_secret_value']);

        $stored = DB::table('repositories')->where('id', $repository->id)->value('access_token');

        $this->assertStringNotContainsString('github_pat_secret_value', $stored);
        $this->assertSame('github_pat_secret_value', decrypt($stored, false));
        $this->assertSame('github_pat_secret_value', $repository->fresh()->accessToken());
    }

    public function test_the_ciphertext_differs_between_repositories_holding_the_same_token(): void
    {
        $first = Repository::factory()->create(['access_token' => 'identical']);
        $second = Repository::factory()->create(['access_token' => 'identical']);

        $this->assertNotSame(
            DB::table('repositories')->where('id', $first->id)->value('access_token'),
            DB::table('repositories')->where('id', $second->id)->value('access_token'),
        );
    }

    public function test_the_access_token_is_excluded_from_serialisation(): void
    {
        $repository = Repository::factory()->create(['access_token' => 'github_pat_secret_value']);

        $this->assertArrayNotHasKey('access_token', $repository->toArray());
        $this->assertArrayNotHasKey('access_token', $repository->jsonSerialize());
        $this->assertStringNotContainsString('github_pat_secret_value', $repository->toJson());
        $this->assertStringNotContainsString('github_pat_secret_value', (string) json_encode(['repo' => $repository]));
        $this->assertStringNotContainsString('github_pat_secret_value', (string) json_encode(Repository::all()));
    }

    public function test_a_queued_model_carries_no_credential(): void
    {
        $repository = Repository::factory()->create(['access_token' => 'github_pat_secret_value']);

        // Laravel serialises a model into a queue payload by its identifier
        // and reloads it on the worker, so no credential travels on the queue.
        $payload = serialize(new RepositoryCarryingJob($repository));

        $this->assertStringNotContainsString('github_pat_secret_value', $payload);
        $this->assertStringContainsString($repository->id, $payload);
    }

    public function test_whether_credentials_are_configured_is_answered_without_decrypting_them(): void
    {
        $this->assertTrue(Repository::factory()->create()->hasCredentials());
        $this->assertFalse(Repository::factory()->withoutCredentials()->create()->hasCredentials());
    }

    public function test_an_identifier_is_an_opaque_ulid(): void
    {
        $repository = Repository::factory()->create();

        $this->assertMatchesRegularExpression('/^[0-9a-hjkmnp-tv-z]{26}$/i', $repository->id);
    }
}
