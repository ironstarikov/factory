<?php

namespace App\Workspaces;

/**
 * One prepared source checkout, described.
 *
 * A Workspace is the return value of a successful preparation and nothing
 * else: it is created only once the clone, the reference resolution and the
 * working branch have all succeeded and been verified, so every field on it
 * describes something that exists on disk. It is deliberately a plain object
 * rather than an Eloquent model — nothing persists a workspace in this
 * milestone, and nothing tracks its lifecycle. Associating workspaces with
 * Factory Requests is where persistence will earn its place.
 *
 * It carries no credential. The token that cloned the repository reached one
 * subprocess environment and ended there; it is not in this object, not in the
 * origin URL, and not in the checkout's Git configuration.
 */
final readonly class Workspace
{
    public function __construct(
        /** The ULID identifying this workspace, and the only thing its paths are named after. */
        public string $id,
        /** The internal ID of the registered repository this was acquired from. */
        public string $repositoryId,
        /** Absolute path of the workspace directory. */
        public string $path,
        /** Absolute path of the Git checkout inside it. */
        public string $repositoryPath,
        /** The Git reference that was asked for, resolved or defaulted to the registered default branch. */
        public string $reference,
        /** The exact commit the reference resolved to, as a full object name. */
        public string $commit,
        /** The local working branch created at that commit, and checked out. */
        public string $branch,
    ) {}

    /**
     * The working branch a given workspace gets.
     *
     * Named after the workspace, never after the repository, the reference or
     * anything a request supplied: the workspace ID is already unique, so the
     * branch is too, and no caller can influence what it is called.
     */
    public static function branchName(string $workspaceId): string
    {
        return 'factory/'.$workspaceId;
    }
}
