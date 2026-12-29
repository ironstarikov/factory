<?php

namespace App\Workspaces;

/**
 * One prepared source checkout, described.
 *
 * A Workspace is the return value of a successful source acquisition and
 * nothing else: it is created only once the clone, the reference resolution
 * and the working branch have all succeeded and been verified, so every field
 * on it describes something that exists on disk. It is deliberately a plain
 * object rather than an Eloquent model: there is no "workspaces" table and no
 * workspace state machine. What persists is the association between one
 * factory request and one workspace, recorded on the request itself, which is
 * enough to rebuild this object in a later process — the FactoryRequest model's
 * "acquiredWorkspace" does exactly that, and nothing here knows about it.
 *
 * A Workspace says nothing about a development environment. A checkout that
 * has also been provisioned is described by a PreparedWorkspace, which carries
 * this object inside it: the two are separate lifecycle concerns, and a
 * workspace outlives every environment provisioned from it.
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

    /**
     * Whether a string is a workspace identifier this Factory would have
     * generated.
     *
     * Workspace IDs are ULIDs and nothing else. This is checked wherever one
     * arrives from outside — an administrative command, say — because the ID
     * becomes a path segment under the workspace root and a Docker label
     * value, and neither may be influenced by anything but Str::ulid().
     */
    public static function isWorkspaceId(string $id): bool
    {
        return preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id) === 1;
    }

    /**
     * Where one workspace identifier resolves to under the configured root.
     *
     * The single answer to that question, so allocation, release, removal and
     * the execution pipeline cannot disagree about it — including across
     * separate processes, which is the whole reason a request persists its
     * workspace identifier rather than a path a caller supplied. The ID is
     * validated first: it becomes a path segment, and nothing but a ULID this
     * Factory generated may do that.
     *
     * @throws WorkspaceException
     */
    public static function pathFor(string $workspaceId): string
    {
        if (! self::isWorkspaceId($workspaceId)) {
            throw WorkspaceException::unknownWorkspace($workspaceId);
        }

        return self::root().DIRECTORY_SEPARATOR.$workspaceId;
    }

    /** The source checkout inside one workspace, by the one convention there is. */
    public static function repositoryPathFor(string $workspacePath): string
    {
        return $workspacePath.DIRECTORY_SEPARATOR.'repository';
    }

    /**
     * The sysadmin-provisioned directory every workspace lives under.
     *
     * The root is not the Factory's: it must already exist, be a directory and
     * be writable, and none of those is repaired here. It is resolved in one
     * place because both source acquisition and environment release have to
     * agree on where a given workspace ID is, including across separate
     * Artisan invocations.
     *
     * @throws WorkspaceException
     */
    public static function root(): string
    {
        $configured = (string) config('factory.workspace.root');

        if (! str_starts_with($configured, DIRECTORY_SEPARATOR)) {
            throw WorkspaceException::workspaceRootNotAbsolute($configured);
        }

        if (! file_exists($configured)) {
            throw WorkspaceException::workspaceRootMissing($configured);
        }

        if (! is_dir($configured)) {
            throw WorkspaceException::workspaceRootNotADirectory($configured);
        }

        if (! is_writable($configured)) {
            throw WorkspaceException::workspaceRootNotWritable($configured);
        }

        return rtrim(realpath($configured) ?: $configured, DIRECTORY_SEPARATOR);
    }
}
