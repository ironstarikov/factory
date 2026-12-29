<?php

namespace App\Workspaces;

/**
 * What releasing one workspace's development environment actually removed.
 *
 * Release is deliberately partial. Only resources whose ownership by this
 * workspace could be *proven* are removed; anything else is left exactly where
 * it is and reported, because deleting a Docker resource the Factory cannot
 * show it owns is worse than leaving one behind. The source checkout, the
 * working branch, local commits and generated files are never touched.
 *
 * An empty release is a normal outcome, not a failure: releasing a workspace
 * whose environment is already gone removes nothing and reports nothing, which
 * is what makes repeated release safe.
 */
final readonly class EnvironmentRelease
{
    public function __construct(
        public string $workspaceId,
        /**
         * Containers that were stopped and removed, by full ID.
         *
         * @var array<int, string>
         */
        public array $containers,
        /**
         * Docker Compose networks that were removed, by name.
         *
         * @var array<int, string>
         */
        public array $networks,
        /**
         * Volumes that were removed, by name.
         *
         * @var array<int, string>
         */
        public array $volumes,
        /**
         * Resources preserved for manual cleanup, each with the reason, so an
         * operator knows what is left and why nothing removed it.
         *
         * @var array<int, string>
         */
        public array $retained,
    ) {}

    public function removedAnything(): bool
    {
        return $this->containers !== [] || $this->networks !== [] || $this->volumes !== [];
    }
}
