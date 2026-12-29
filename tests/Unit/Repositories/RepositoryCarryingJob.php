<?php

namespace Tests\Unit\Repositories;

use App\Models\Repository;
use Illuminate\Queue\SerializesModels;

/**
 * A stand-in for any future job that is handed a repository.
 *
 * Only here to be serialised the way the queue serialises a job, so a test can
 * look at what would actually travel in a queue message.
 */
final class RepositoryCarryingJob
{
    use SerializesModels;

    public function __construct(public Repository $repository) {}
}
