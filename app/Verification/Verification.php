<?php

namespace App\Verification;

use App\Workspaces\EnvironmentRelease;
use Illuminate\Support\Carbon;

/**
 * One repository that passed verification in full, described.
 *
 * It exists only for a verification that completed every mandatory operation,
 * cleanup included, and was then recorded. A verification that failed anywhere
 * produces a VerificationException instead, and never one of these.
 *
 * What it says is deliberately narrow: that at one exact commit, with the
 * credential registered at the time, the Factory could acquire the source,
 * publish and remove its own branch, read the repository's pull requests, and
 * build and use the development environment the repository declares. It is not
 * a health score, not a guarantee about any later commit, and not a statement
 * about write access to pull requests, which verification never exercises.
 */
final readonly class Verification
{
    public function __construct(
        public string $repositoryId,
        public string $repositoryName,
        /** The exact commit that was acquired, published and built. */
        public string $commit,
        /** When the verification was recorded, which is after cleanup. */
        public Carbon $verifiedAt,
        /** The temporary branch that was published and then deleted again. */
        public string $branch,
        /** How many pull requests the one page read carried; zero is a success. */
        public int $pullRequests,
        /**
         * The readiness checks the development environment passed.
         *
         * @var array<int, string>
         */
        public array $readiness,
        /** What releasing the verification environment removed. */
        public EnvironmentRelease $release,
        /** Whether the repository is enabled now that this has been recorded. */
        public bool $enabled,
    ) {}
}
