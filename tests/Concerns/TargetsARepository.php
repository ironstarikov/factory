<?php

namespace Tests\Concerns;

use App\Models\Repository;

/**
 * A registered repository for intake tests to submit work against.
 *
 * Every admitted request needs one, so the tests that are about something
 * else — capacity, idempotence, transport parity — get it from here rather
 * than registering a repository each time they build an envelope. The tests
 * that are about admission itself register their own, in whatever state they
 * are testing.
 */
trait TargetsARepository
{
    private ?Repository $registeredRepository = null;

    /** An enabled, verified, credentialled repository: what admission accepts. */
    protected function registeredRepository(): Repository
    {
        return $this->registeredRepository ??= Repository::factory()->enabled()->verified()->create();
    }

    /**
     * Add targeting to an envelope that does not state its own.
     *
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    protected function targeted(array $envelope): array
    {
        if (array_key_exists('repository_id', $envelope)) {
            return $envelope;
        }

        return ['repository_id' => $this->registeredRepository()->id] + $envelope;
    }
}
