<?php

namespace App\Workspaces;

use App\Execution\WorkspaceOwnership;
use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Models\Repository;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * The Factory's one way of obtaining somewhere to work on a registered
 * repository.
 *
 * Given a registered repository and, optionally, a Git reference, it allocates
 * an isolated workspace, clones the repository into it with that repository's
 * own credential, resolves the reference to an exact commit, and creates a
 * local working branch there. What it returns is a Workspace describing a
 * checkout that has been verified to exist; what it never returns is a
 * Workspace for a preparation that failed.
 *
 * On top of that it offers the three operations a development environment
 * needs — provision, execute, release — and one convenience that combines
 * acquisition with provisioning. Those are delegated to App\Workspaces\
 * DevContainers, because Git and the Dev Container CLI have nothing in common
 * beyond both being subprocesses, and because the two lifecycles are genuinely
 * separate: a checkout outlives every environment provisioned from it, and
 * releasing an environment never touches the source.
 *
 * It is deliberately concrete. There is no workspace provider interface and no
 * repository host abstraction: GitHub is the only supported host, Git is the
 * only supported tool, and a second host would be a second problem.
 *
 * It also does not ask whether a repository is *enabled*. Repository
 * verification has to acquire a repository's source in order to decide whether
 * it can be enabled at all, so refusing disabled repositories here would make
 * onboarding impossible. Enforcing that ordinary work only targets enabled
 * repositories belongs to Factory Request execution, which is the caller that
 * has a request to refuse.
 *
 * Three rules shape the implementation, and all three are about the credential:
 *
 * - The token reaches exactly one subprocess — the authenticated clone — and
 *   does so through that subprocess's own environment. It is never embedded in
 *   a URL, written to a Git config, or passed as an argument where "ps" would
 *   show it. Local Git operations run without it.
 * - Nothing global is read or changed. Every invocation disables the system and
 *   global Git configuration outright, so no inherited credential helper, URL
 *   rewrite or redirect policy can redirect an authenticated fetch or supply a
 *   different identity.
 * - No subprocess output is ever forwarded. Failures are classified by how the
 *   command failed; the sentence an administrator reads is written in
 *   WorkspaceException.
 */
class WorkspaceManager
{
    /**
     * Git options applied to every invocation, authenticated or not.
     *
     * The credential helper list is emptied and then re-populated with exactly
     * one entry, scoped to the one host the Factory talks to, so the GitHub
     * CLI is the only thing that can answer a credential prompt and can only
     * answer it for github.com. The CLI in turn reads GH_TOKEN from the
     * environment below, which takes precedence over whatever identity happens
     * to be logged in on the host.
     *
     * Redirects are refused. Git follows an initial HTTP redirect by default,
     * and a redirect is a way for an authenticated request to arrive somewhere
     * other than where it was addressed.
     */
    private const ISOLATION = [
        '-c', 'credential.helper=',
        '-c', 'credential.https://github.com.helper=!gh auth git-credential',
        '-c', 'credential.interactive=never',
        '-c', 'http.followRedirects=false',
        '-c', 'advice.detachedHead=false',
    ];

    public function __construct(
        private readonly GitHub $github,
        private readonly DevContainers $devContainers,
    ) {}

    /**
     * Prepare a workspace containing a checkout of one registered repository.
     *
     * @param  Repository  $repository  An existing registered repository, enabled or not.
     * @param  string|null  $reference  A branch, a tag or a full commit ID; its
     *                                  registered default branch when omitted.
     * @param  string|null  $workspaceId  A workspace identifier the caller has
     *                                    already reserved; a freshly generated
     *                                    one when omitted.
     *
     * @throws WorkspaceException
     */
    public function checkout(Repository $repository, ?string $reference = null, ?string $workspaceId = null): Workspace
    {
        // Everything that can be settled without touching the filesystem is
        // settled first, so a bad request never leaves a workspace behind.
        try {
            $this->confirmIdentity($repository);
        } catch (WorkspaceException $e) {
            // Reaching the repository at all is its own stage: a credential
            // GitHub rejects and a repository that will not clone are
            // different diagnoses for whoever reads the failure.
            throw $e->during('repository-access');
        }

        $reference = $this->requestedReference($repository, $reference);

        [$id, $path] = $this->allocate($workspaceId);

        try {
            $repositoryPath = Workspace::repositoryPathFor($path);

            $this->cloneRepository($repository, $repositoryPath);

            $commit = $this->resolve($repositoryPath, $reference);
            $branch = $this->createWorkingBranch($repositoryPath, $id, $commit);

            $this->verify($repositoryPath, $repository, $branch, $commit);
        } catch (WorkspaceException $e) {
            // The workspace is kept exactly as it is. Reporting where it is, is
            // the whole of the recovery story: nothing is deleted, repaired,
            // retried or scheduled for cleanup.
            throw $e->during('source-acquisition')->inWorkspace($id, $path, $repositoryPath ?? null);
        }

        return new Workspace(
            id: $id,
            repositoryId: $repository->id,
            path: $path,
            repositoryPath: $repositoryPath,
            reference: $reference,
            commit: $commit,
            branch: $branch,
        );
    }

    /**
     * Acquire a repository's source and provision its development environment.
     *
     * The one operation onboarding and execution will call when what they need
     * is somewhere to work, rather than merely somewhere to read. It is a
     * composition of the two steps and nothing more: a checkout, then the
     * environment that checkout declares.
     *
     * A failure in either half leaves everything it produced in place. In
     * particular, a workspace whose source was acquired and whose environment
     * then failed keeps its checkout, its working branch and the container's
     * remains, because that is what there is to inspect.
     *
     * @param  Repository  $repository  An existing registered repository, enabled or not.
     * @param  string|null  $reference  A branch, a tag or a full commit ID; its
     *                                  registered default branch when omitted.
     * @param  string|null  $workspaceId  A workspace identifier the caller has
     *                                    already reserved; a freshly generated
     *                                    one when omitted.
     *
     * @throws WorkspaceException
     */
    public function prepare(
        Repository $repository,
        ?string $reference = null,
        ?string $workspaceId = null,
    ): PreparedWorkspace {
        return $this->provision($this->checkout($repository, $reference, $workspaceId));
    }

    /**
     * Provision the development environment an already-acquired checkout
     * declares.
     *
     * Separate from checkout on purpose: repository verification acquires
     * source before it knows whether an environment can be built from it, and
     * a workspace may legitimately be provisioned again after its environment
     * has been released.
     *
     * @throws WorkspaceException
     */
    public function provision(Workspace $workspace): PreparedWorkspace
    {
        return $this->devContainers->provision($workspace);
    }

    /**
     * Run one command inside a prepared development environment.
     *
     * The command is an argument array. A non-zero exit code comes back as a
     * result, because a test command reporting failing tests is an engineering
     * answer rather than an infrastructure failure.
     *
     * @param  array<int, string>  $command
     * @param  int|null  $timeout  Seconds; the configured command timeout when omitted.
     *
     * @throws WorkspaceException
     */
    public function execute(PreparedWorkspace $prepared, array $command, ?int $timeout = null): CommandResult
    {
        return $this->devContainers->execute($prepared, $command, $timeout);
    }

    /**
     * Release the container resources of one workspace's environment.
     *
     * Addressed by workspace identifier, including when a PreparedWorkspace is
     * at hand, because releasing usually happens in a later process than
     * provisioning and both paths must prove ownership the same way. The
     * checkout, the working branch, local commits, generated files and the
     * workspace directory itself all survive.
     *
     * Refused while a strategy execution owns the workspace.
     *
     * @throws WorkspaceException
     */
    public function release(PreparedWorkspace|Workspace|string $workspace): EnvironmentRelease
    {
        $id = match (true) {
            $workspace instanceof PreparedWorkspace => $workspace->workspaceId(),
            $workspace instanceof Workspace => $workspace->id,
            default => $workspace,
        };

        return WorkspaceOwnership::whenReleased($id, fn (): EnvironmentRelease => $this->devContainers->release($id));
    }

    /** Where sanitised diagnostics from the last failed provisioning were retained. */
    public function diagnosticsPath(): ?string
    {
        return $this->devContainers->diagnosticsPath();
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing the working branch
    |--------------------------------------------------------------------------
    |
    | The minimum needed to establish that the Factory may write to a
    | repository: push the one branch a workspace already owns, read the remote
    | back, and delete it again. Nothing else is ever pushed — not the default
    | branch, not a tag, not a branch some caller named — and nothing is
    | committed, amended or modified in order to have something to push.
    |
    | Every remote update here is conditional. Creation requires that the
    | remote branch does not exist; deletion requires that it still points at
    | the exact commit this Factory published. Both are expressed as Git ref
    | leases rather than as a check followed by an unconditional write, because
    | only the lease is decided by the remote at the moment it writes.
    |
    */

    /**
     * Publish a workspace's own working branch to the registered repository.
     *
     * Creation only, established twice over. The lease is an empty expected
     * value, which Git requires the remote ref to be absent for; and the
     * machine-readable push result then has to report that this exact ref was
     * **newly created**. The second check is not redundant: a remote branch
     * that already exists at the very commit being pushed makes Git report a
     * successful, "up to date" push without updating any ref, and a successful
     * exit code would otherwise be read as "the Factory created this branch"
     * for a branch somebody else owns.
     *
     * Nothing short of a creation is treated as one. An up-to-date result, a
     * fast-forward, a forced update and an unparseable result are all refused
     * here, and none of them lets the caller reach deletion.
     *
     * @throws WorkspaceException
     */
    public function publish(Repository $repository, Workspace $workspace): void
    {
        $branch = $this->factoryBranch($workspace);
        $ref = 'refs/heads/'.$branch;
        $destination = $this->destination($repository);

        // The branch is pushed at whatever it points at now, so what it points
        // at now has to be the commit this workspace was prepared at.
        if ($this->revParse($workspace->repositoryPath, $ref) !== $workspace->commit) {
            throw WorkspaceException::branchNotAtCommit($branch);
        }

        $result = $this->run(
            [
                '-C', $workspace->repositoryPath,
                'push',
                // All or nothing, and no repository-owned hook may run.
                '--atomic',
                '--no-verify',
                '--porcelain',
                // An empty expected value: the remote ref must not exist.
                '--force-with-lease='.$ref.':',
                // An explicit, fully qualified refspec to an explicit
                // destination. Nothing is inferred from the current branch,
                // from push.default, from a configured upstream or from the
                // checkout's own remotes, and no other ref is in the push.
                '--', $destination, $ref.':'.$ref,
            ],
            $repository->accessToken(),
            'Publishing the working branch',
        );

        if ($result->successful()) {
            $this->confirmCreated($result->output(), $branch, $ref.':'.$ref, $workspace->commit);

            return;
        }

        // A failed push is not evidence that nothing was published, so the
        // remote is asked. Output is never read for this: Git prints the URL
        // it pushed to and the helper it asked.
        $published = $this->remoteCommit($repository, $workspace, $branch);

        throw match (true) {
            // Nothing is there: the remote refused the creation outright.
            $published === null => WorkspaceException::publishRejected($branch),
            // A branch of that name is there, holding something else. The
            // lease refused it, nothing was overwritten, and it is not the
            // Factory's to clean up.
            $published !== $workspace->commit => WorkspaceException::publishRejected($branch),
            // It is there, at exactly what was being pushed, and the push
            // nonetheless failed. Whether this Factory put it there cannot be
            // established, so it is reported rather than deleted.
            default => WorkspaceException::publishUncertain($branch, $workspace->commit),
        };
    }

    /**
     * Require the push result to say that this exact ref was created.
     *
     * "--porcelain" gives one line per ref in a stable, machine-readable
     * format: a status character, a tab, the refspec, a tab, a summary. The
     * status character is the whole of the answer — "*" is a newly created
     * ref, "=" is a ref that was already exactly this, " " is a fast-forward
     * of someone else's branch and "+" is a forced update of one — and only
     * the first means the Factory published this branch.
     *
     * Anything else is treated conservatively. A branch that was already there
     * is not the Factory's to delete; a result that cannot be read leaves
     * ownership unknown, which is reported rather than assumed either way.
     *
     * @throws WorkspaceException
     */
    private function confirmCreated(string $output, string $branch, string $refspec, string $commit): void
    {
        $status = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $fields = explode("\t", $line);

            if (count($fields) >= 2 && $fields[1] === $refspec) {
                $status = $fields[0];

                break;
            }
        }

        if ($status === '*') {
            return;
        }

        throw match ($status) {
            // The remote already had this branch, at this very commit. The
            // push updated nothing, so this is somebody else's branch that
            // happens to share a name — and it is neither claimed nor deleted.
            '=' => WorkspaceException::branchAlreadyExisted($branch, $commit),
            // A ref update that was not a creation: the lease should have made
            // this impossible, so what happened is not understood.
            default => WorkspaceException::publishUncertain($branch, $commit),
        };
    }

    /**
     * Confirm that the remote branch exists and is the commit that was
     * published.
     *
     * A push that reported success is not proof that the remote holds what was
     * meant to reach it, and the commit is read back before anything downstream
     * treats publishing as established.
     *
     * @return string The commit the remote branch points at.
     *
     * @throws WorkspaceException
     */
    public function confirmPublished(Repository $repository, Workspace $workspace): string
    {
        $branch = $this->factoryBranch($workspace);
        $published = $this->remoteCommit($repository, $workspace, $branch);

        if ($published === null) {
            throw WorkspaceException::publishedBranchMissing($branch);
        }

        if ($published !== $workspace->commit) {
            throw WorkspaceException::publishedBranchMismatch($branch, $workspace->commit, $published);
        }

        return $published;
    }

    /**
     * Delete the published branch again, if and only if it is still ours.
     *
     * The lease names the exact commit this Factory published. If anything has
     * written to that branch in the meantime the deletion is refused by the
     * remote rather than by a check here, so there is no window between
     * deciding and deleting.
     *
     * @param  string  $commit  The commit publishing established on the remote.
     *
     * @throws WorkspaceException
     */
    public function unpublish(Repository $repository, Workspace $workspace, string $commit): void
    {
        $branch = $this->factoryBranch($workspace);
        $ref = 'refs/heads/'.$branch;

        $result = $this->run(
            [
                '-C', $workspace->repositoryPath,
                'push',
                '--atomic',
                '--no-verify',
                '--porcelain',
                // Delete only while the remote ref is still exactly this.
                '--force-with-lease='.$ref.':'.$commit,
                '--', $this->destination($repository), ':'.$ref,
            ],
            $repository->accessToken(),
            'Deleting the temporary remote branch',
        );

        if (! $result->successful()) {
            $remaining = $this->remoteCommit($repository, $workspace, $branch);

            throw match (true) {
                $remaining === null => WorkspaceException::remoteBranchRemains($branch, $commit),
                $remaining !== $commit => WorkspaceException::remoteBranchMoved($branch, $commit),
                default => WorkspaceException::remoteBranchRemains($branch, $commit),
            };
        }

        $this->confirmUnpublished($repository, $workspace, $commit);
    }

    /**
     * Confirm that the temporary remote branch is gone.
     *
     * The remote is asked rather than the deletion being taken on trust: a
     * verification that leaves a branch on someone's repository has not
     * cleaned up after itself, whatever the push reported. It is part of
     * deleting, not a later reassurance — every authenticated operation
     * finishes before a repository's own code is ever executed.
     *
     * @throws WorkspaceException
     */
    public function confirmUnpublished(Repository $repository, Workspace $workspace, string $commit): void
    {
        $branch = $this->factoryBranch($workspace);
        $remaining = $this->remoteCommit($repository, $workspace, $branch);

        if ($remaining !== null) {
            throw $remaining === $commit
                ? WorkspaceException::remoteBranchRemains($branch, $commit)
                : WorkspaceException::remoteBranchMoved($branch, $commit);
        }
    }

    /**
     * What the remote says one branch points at, or null if it has no such
     * branch.
     *
     * @throws WorkspaceException
     */
    private function remoteCommit(Repository $repository, Workspace $workspace, string $branch): ?string
    {
        $ref = 'refs/heads/'.$branch;

        $result = $this->run(
            ['-C', $workspace->repositoryPath, 'ls-remote', '--heads', '--', $this->destination($repository), $ref],
            $repository->accessToken(),
            'Reading the remote branch',
        );

        if (! $result->successful()) {
            throw WorkspaceException::remoteNotReadable($branch);
        }

        foreach (preg_split('/\R/', trim($result->output())) ?: [] as $line) {
            [$commit, $name] = array_pad(preg_split('/\s+/', trim($line), 2) ?: [], 2, '');

            if ($name === $ref && preg_match('/^[0-9a-f]{40}$/', (string) $commit) === 1) {
                return $commit;
            }
        }

        return null;
    }

    /**
     * Where an authenticated Git operation is allowed to go.
     *
     * The registered clone URL, re-validated as the canonical credential-free
     * HTTPS URL for the registered repository name, and passed to Git as an
     * explicit destination rather than as the remote name "origin".
     *
     * The distinction matters because "origin" is read out of the checkout's
     * own configuration, and a checkout is a directory a repository's own
     * development environment can write to. Naming the URL means no remote
     * definition, push URL or configuration written inside a workspace can
     * decide where a credential is sent. The invocation's isolation options
     * already rule out the global and system configuration.
     *
     * @throws WorkspaceException
     */
    private function destination(Repository $repository): string
    {
        if (! GitHub::isCanonicalCloneUrl((string) $repository->clone_url, (string) $repository->name)) {
            throw WorkspaceException::unsafeCloneUrl((string) $repository->name);
        }

        return (string) $repository->clone_url;
    }

    /**
     * The one branch of a workspace that may ever reach a remote.
     *
     * Derived from the workspace identifier, never taken from a caller. It is
     * re-derived rather than read off the Workspace so that no object handed
     * in from anywhere can nominate a branch — a default branch above all — as
     * the thing to push or delete.
     *
     * @throws WorkspaceException
     */
    private function factoryBranch(Workspace $workspace): string
    {
        if (! Workspace::isWorkspaceId($workspace->id)
            || $workspace->branch !== Workspace::branchName($workspace->id)) {
            throw WorkspaceException::notAFactoryBranch($workspace->branch);
        }

        return $workspace->branch;
    }

    /*
    |--------------------------------------------------------------------------
    | Removing a workspace
    |--------------------------------------------------------------------------
    */

    /**
     * Delete one workspace directory and everything inside it.
     *
     * The counterpart of allocation, and the only thing in the Factory that
     * deletes a checkout. It exists for temporary administrative workspaces —
     * the ones repository verification creates and must not leave behind — and
     * it is addressed by workspace identifier for the same reason release is:
     * the identifier resolves to exactly one path under the configured root,
     * and no host path from a caller is accepted in its place.
     *
     * It removes a *checkout*, not an environment. Releasing the development
     * environment first is the caller's business; this never stops a container
     * and never touches Docker.
     *
     * Refused while a strategy execution owns the workspace.
     *
     * @throws WorkspaceException
     */
    public function discard(Workspace|string $workspace): void
    {
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        WorkspaceOwnership::whenReleased($id, fn () => $this->removeWorkspace($id));
    }

    /** @throws WorkspaceException */
    private function removeWorkspace(string $id): void
    {
        if (! Workspace::isWorkspaceId($id)) {
            throw WorkspaceException::unknownWorkspace($id);
        }

        $root = Workspace::root();
        $path = $root.DIRECTORY_SEPARATOR.$id;

        if (! is_dir($path)) {
            throw WorkspaceException::unknownWorkspace($id);
        }

        // The path is built from the root and a validated ULID, so this holds
        // by construction. It is asserted because the consequence of it not
        // holding is a recursive deletion somewhere else entirely.
        $resolved = realpath($path);

        if ($resolved === false || dirname($resolved) !== $root || basename($resolved) !== $id) {
            throw WorkspaceException::workspaceNotRemovable('it does not resolve to a directory directly under the workspace root');
        }

        if (is_link($path)) {
            throw WorkspaceException::workspaceNotRemovable('it is a symbolic link, not a workspace directory');
        }

        // Checked before anything is deleted, so a workspace containing a
        // mount point is refused whole rather than half removed. A checkout
        // can contain whatever its repository put there, and a development
        // environment can leave a mount behind; neither is this Factory's to
        // delete, and a recursive removal that crosses into one would be
        // deleting something it was never given.
        $foreign = $this->foreignFilesystem($resolved, $this->deviceOf($resolved));

        if ($foreign !== null) {
            throw WorkspaceException::workspaceNotRemovable(sprintf(
                '[%s] is on a different filesystem from the workspace itself, so it was not descended into',
                $foreign,
            ));
        }

        $this->removeTree($resolved);

        if (file_exists($path)) {
            throw WorkspaceException::workspaceNotRemoved($path);
        }
    }

    /**
     * The first directory in a tree that lives on another filesystem.
     *
     * Symbolic links are not followed, so this reports mount points only:
     * a directory whose own device differs from the workspace's is somewhere
     * else, whatever its path says.
     */
    private function foreignFilesystem(string $path, ?int $device): ?string
    {
        if ($device === null) {
            return null;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path.DIRECTORY_SEPARATOR.$entry;

            if (is_link($child) || ! is_dir($child)) {
                continue;
            }

            if ($this->deviceOf($child) !== $device) {
                return $child;
            }

            $foreign = $this->foreignFilesystem($child, $device);

            if ($foreign !== null) {
                return $foreign;
            }
        }

        return null;
    }

    /** The filesystem one path is on, or null when it cannot be determined. */
    private function deviceOf(string $path): ?int
    {
        $stat = @lstat($path);

        return is_array($stat) && isset($stat['dev']) ? (int) $stat['dev'] : null;
    }

    /**
     * Remove a directory tree, depth first, without following symbolic links.
     *
     * A link is unlinked, never descended into: a checkout may contain
     * whatever its repository put there, and a link pointing out of the
     * workspace must not become a deletion outside it.
     */
    private function removeTree(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path.DIRECTORY_SEPARATOR.$entry;

            if (is_link($child) || ! is_dir($child)) {
                if (! @unlink($child)) {
                    // Git writes its objects read-only; the directory holding
                    // them is what has to permit the removal.
                    @chmod($path, 0o700);
                    @unlink($child);
                }

                continue;
            }

            $this->removeTree($child);
        }

        if (! @rmdir($path)) {
            @chmod($path, 0o700);
            @rmdir($path);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Repository identity
    |--------------------------------------------------------------------------
    |
    | A registration records who a repository was. Before a credential is used
    | to clone it, GitHub is asked who it is now, and the two must agree. A
    | repository that has been renamed, transferred, re-created or replaced is
    | a failure to report, not a record to quietly rewrite: the Factory never
    | synchronises repository metadata on its own.
    |
    */

    /** @throws WorkspaceException */
    public function confirmIdentity(Repository $repository): void
    {
        $token = $repository->accessToken();

        if ($token === null || trim($token) === '') {
            throw WorkspaceException::missingCredentials($repository->name);
        }

        if (! GitHub::isRepositoryName($repository->name)) {
            throw WorkspaceException::identityNotConfirmed(
                $repository->name,
                GitHubException::invalidRepositoryName()->getMessage(),
            );
        }

        // Checked before the network call: a clone URL the Factory would refuse
        // to use should not cost a GitHub round trip to discover.
        if (! GitHub::isCanonicalCloneUrl($repository->clone_url ?? '', $repository->name)) {
            throw WorkspaceException::unsafeCloneUrl($repository->name);
        }

        try {
            $metadata = $this->github->repository($repository->name, $token);
        } catch (GitHubException $e) {
            // GitHubException messages are written by this application, so
            // forwarding one is not forwarding subprocess output.
            throw WorkspaceException::identityNotConfirmed($repository->name, $e->getMessage());
        }

        if ($metadata->id !== $repository->github_id) {
            throw WorkspaceException::identityMismatch($repository->name, $repository->github_id, $metadata->id);
        }

        if ($metadata->name !== $repository->name) {
            throw WorkspaceException::renamed($repository->name, $metadata->name);
        }

        if ($metadata->cloneUrl !== $repository->clone_url) {
            throw WorkspaceException::sourceLocationChanged($repository->name);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace allocation
    |--------------------------------------------------------------------------
    */

    /**
     * Claim one new, private workspace directory under the configured root.
     *
     * The root is the sysadmin's: it must already exist, be a directory and be
     * writable, and none of those is repaired here. Inside it, the directory is
     * named after a ULID and nothing else — not the repository, not the
     * reference, not anything a request supplied — so no caller can influence a
     * path, collide with another workspace, or reach outside the root.
     *
     * The identifier is normally generated here. A caller that has already
     * *reserved* one may supply it instead, which is what the execution
     * pipeline does: a request records its workspace identifier in the same
     * conditional UPDATE that claims the request, before anything external
     * happens, so that a duplicate delivery cannot allocate a second workspace.
     * A supplied identifier is still only ever a ULID — it is validated as one
     * here, by the same rule that validates a generated one, and a host path
     * is never accepted in its place.
     *
     * @param  string|null  $reserved  A workspace identifier already reserved by the caller.
     * @return array{0: string, 1: string} The workspace ID and its absolute path.
     *
     * @throws WorkspaceException
     */
    private function allocate(?string $reserved = null): array
    {
        $root = Workspace::root();
        $id = $reserved ?? (string) Str::ulid();

        // The ULID alphabet contains no separator and no dot, so this holds by
        // construction for a generated identifier; it is asserted because the
        // consequence of it not holding would be a path outside the root, and
        // because a reserved identifier arrives from a persisted column.
        if (! Workspace::isWorkspaceId($id)) {
            throw $reserved === null
                ? WorkspaceException::allocationFailed($root)
                : WorkspaceException::unknownWorkspace($id);
        }

        $path = $root.DIRECTORY_SEPARATOR.$id;

        if (file_exists($path)) {
            throw WorkspaceException::workspaceExists($path);
        }

        // 0700, explicitly re-applied: mkdir's mode is masked by the process
        // umask, and a workspace holds a checkout of private source.
        if (! @mkdir($path, 0o700)) {
            throw file_exists($path)
                ? WorkspaceException::workspaceExists($path)
                : WorkspaceException::allocationFailed($path);
        }

        @chmod($path, 0o700);

        return [$id, $path];
    }

    /*
    |--------------------------------------------------------------------------
    | Source acquisition
    |--------------------------------------------------------------------------
    */

    /**
     * Clone the registered repository into the workspace.
     *
     * A fresh, ordinary clone every time: no mirror, no shared object store,
     * no reference repository and no shallow history, because every one of
     * those couples one workspace to another or to a cache the Factory would
     * then have to own. Submodules are deliberately not initialised.
     *
     * @throws WorkspaceException
     */
    private function cloneRepository(Repository $repository, string $destination): void
    {
        $result = $this->run(
            [
                'clone',
                '--origin', 'origin',
                '--no-recurse-submodules',
                // The URL is the validated canonical one and the destination is
                // ours; "--" makes that explicit rather than relied upon.
                '--', $repository->clone_url, $destination,
            ],
            $repository->accessToken(),
            'Cloning the repository',
        );

        if ($result->successful()) {
            return;
        }

        $output = $result->output().$result->errorOutput();

        // Classified from the output and then discarded. Git echoes the URL it
        // fetched and the helper it asked, so none of it is ever shown.
        $rejected = preg_match(
            '/Authentication failed|could not read Username|could not read Password|Invalid username or password'
                .'|HTTP 401|HTTP 403|terminal prompts disabled|Repository not found|403 Forbidden/i',
            $output,
        ) === 1;

        throw $rejected
            ? WorkspaceException::authenticationFailed($repository->name)
            : WorkspaceException::cloneFailed($repository->name);
    }

    /*
    |--------------------------------------------------------------------------
    | Reference resolution
    |--------------------------------------------------------------------------
    */

    /**
     * The reference this checkout was asked for, validated.
     *
     * An omitted reference means the repository's registered default branch. An
     * invalid one means a failure: there is no falling back to the default
     * branch when something specific was asked for and could not be had.
     *
     * @throws WorkspaceException
     */
    private function requestedReference(Repository $repository, ?string $reference): string
    {
        $reference = trim((string) ($reference ?? $repository->default_branch));

        if (! self::isReference($reference)) {
            throw WorkspaceException::invalidReference($reference);
        }

        return $reference;
    }

    /**
     * Whether a string is a reference this Factory will look up.
     *
     * The rule itself lives in {@see GitReference}, because request intake
     * validates a submitted reference against exactly the same alphabet long
     * before a clone exists to look it up in.
     */
    private static function isReference(string $reference): bool
    {
        return GitReference::isValid($reference);
    }

    /**
     * Resolve a validated reference to an exact commit in the clone.
     *
     * Each supported kind of reference is looked up as a fully qualified name,
     * so nothing is left to Git's own disambiguation rules and no part of the
     * value is ever interpreted as a revision expression. A name that is both
     * a branch and a tag resolves if the two agree and is rejected with an
     * explanation if they do not — the one case where guessing would be
     * indistinguishable from being right.
     *
     * Pull request references and arbitrary remote refspecs are not supported.
     *
     * @throws WorkspaceException
     */
    private function resolve(string $repositoryPath, string $reference): string
    {
        if (preg_match('/^[0-9a-f]{40}$/', $reference) === 1) {
            return $this->revParse($repositoryPath, $reference)
                ?? throw WorkspaceException::referenceNotFound($reference);
        }

        $branch = $this->remoteBranch($repositoryPath, $reference);
        $tag = $this->revParse($repositoryPath, 'refs/tags/'.$reference);

        if ($branch !== null && $tag !== null && $branch !== $tag) {
            throw WorkspaceException::ambiguousReference($reference);
        }

        return $branch ?? $tag ?? throw WorkspaceException::referenceNotFound($reference);
    }

    /**
     * The commit a remote-tracking branch of that name points at.
     *
     * A clone records "refs/remotes/origin/HEAD" as a symbolic reference to
     * whichever branch the remote calls its default. It is an alias, not a
     * branch, and resolving an explicit "HEAD" through it would quietly hand
     * back the default branch for a reference that names nothing — exactly the
     * silent fallback reference resolution refuses everywhere else. Symbolic
     * remote references are therefore not branches here. A genuine tag called
     * "HEAD" still resolves, because that is a real reference someone created.
     *
     * @throws WorkspaceException
     */
    private function remoteBranch(string $repositoryPath, string $reference): ?string
    {
        $candidate = 'refs/remotes/origin/'.$reference;

        $symbolic = $this->run(
            ['-C', $repositoryPath, 'symbolic-ref', '--quiet', '--end-of-options', $candidate],
            null,
            'Resolving the Git reference',
        );

        if ($symbolic->successful() && trim($symbolic->output()) !== '') {
            return null;
        }

        return $this->revParse($repositoryPath, $candidate);
    }

    /**
     * The commit one candidate name points at, or null if it names nothing.
     *
     * "^{commit}" is what makes this a resolution rather than a lookup: an
     * annotated tag is peeled to the commit it tags, and anything that is not
     * a commit at all fails here rather than later.
     *
     * @throws WorkspaceException
     */
    private function revParse(string $repositoryPath, string $candidate): ?string
    {
        $result = $this->run(
            ['-C', $repositoryPath, 'rev-parse', '--verify', '--quiet', '--end-of-options', $candidate.'^{commit}'],
            null,
            'Resolving the Git reference',
        );

        $commit = trim($result->output());

        return $result->successful() && preg_match('/^[0-9a-f]{40}$/', $commit) === 1
            ? $commit
            : null;
    }

    /*
    |--------------------------------------------------------------------------
    | The working branch
    |--------------------------------------------------------------------------
    */

    /**
     * Create and check out this workspace's working branch at the resolved
     * commit.
     *
     * Every workspace gets one, unconditionally: work happens on a branch, and
     * what the Factory will eventually do with that branch is not this
     * milestone's business. Nothing is pushed and no remote branch is created.
     *
     * @throws WorkspaceException
     */
    private function createWorkingBranch(string $repositoryPath, string $workspaceId, string $commit): string
    {
        $branch = Workspace::branchName($workspaceId);

        $result = $this->run(
            ['-C', $repositoryPath, 'checkout', '--no-track', '-b', $branch, $commit],
            null,
            'Creating the working branch',
        );

        if (! $result->successful()) {
            throw WorkspaceException::branchCreationFailed($branch);
        }

        return $branch;
    }

    /**
     * Confirm that the checkout is the one that was asked for, and is usable.
     *
     * Each of these has been arranged above; they are read back from Git
     * because a Workspace that describes something other than what is on disk
     * is worse than a failure.
     *
     * @throws WorkspaceException
     */
    private function verify(string $repositoryPath, Repository $repository, string $branch, string $commit): void
    {
        if ($this->revParse($repositoryPath, 'HEAD') !== $commit) {
            throw WorkspaceException::checkoutNotUsable('HEAD is not the resolved source commit');
        }

        if ($this->inspect($repositoryPath, ['rev-parse', '--abbrev-ref', 'HEAD']) !== $branch) {
            throw WorkspaceException::checkoutNotUsable(sprintf('the branch [%s] is not checked out', $branch));
        }

        if ($this->inspect($repositoryPath, ['status', '--porcelain']) !== '') {
            throw WorkspaceException::checkoutNotUsable('the working directory is not clean');
        }

        // The origin the clone recorded must be the canonical, credential-free
        // URL it was given. Nothing writes a credential into a remote URL, and
        // this is where that is confirmed rather than assumed.
        if ($this->inspect($repositoryPath, ['remote', 'get-url', 'origin']) !== $repository->clone_url) {
            throw WorkspaceException::checkoutNotUsable('the origin remote is not the registered clone URL');
        }
    }

    /**
     * Read one fact back out of the prepared checkout.
     *
     * @param  array<int, string>  $arguments
     *
     * @throws WorkspaceException
     */
    private function inspect(string $repositoryPath, array $arguments): string
    {
        $result = $this->run(['-C', $repositoryPath, ...$arguments], null, 'Verifying the checkout');

        if (! $result->successful()) {
            throw WorkspaceException::checkoutNotUsable('the Git repository could not be inspected');
        }

        return trim($result->output());
    }

    /*
    |--------------------------------------------------------------------------
    | Running Git
    |--------------------------------------------------------------------------
    */

    /**
     * Run one Git subprocess under a bounded timeout.
     *
     * @param  array<int, string>  $arguments  Arguments after the isolation options.
     * @param  string|null  $token  Supplied only for the one operation that needs
     *                              to authenticate; absent, and actively removed
     *                              from the inherited environment, otherwise.
     *
     * @throws WorkspaceException
     */
    private function run(array $arguments, ?string $token, string $operation): ProcessResult
    {
        try {
            return Process::env($this->environment($token))
                ->timeout($this->timeout())
                // An argument list, not a command string: nothing here reaches a
                // shell, so no reference, path or URL can become an argument of
                // its own however it is spelled.
                ->run(['git', ...self::ISOLATION, ...$arguments]);
        } catch (ProcessTimedOutException) {
            throw WorkspaceException::timedOut($operation, $this->timeout());
        } catch (Throwable) {
            throw WorkspaceException::gitMissing();
        }
    }

    /**
     * The environment one Git subprocess runs with.
     *
     * Values of false are removals: the inherited environment is the host's,
     * and an ambient GH_TOKEN, GITHUB_TOKEN or askpass helper is exactly the
     * kind of alternative credential this service exists to rule out.
     *
     * Disabling the system and global Git configuration is what makes the
     * guarantees above hold whatever is on the host: an "insteadOf" rewrite, a
     * stored credential helper or a relaxed redirect policy in ~/.gitconfig
     * cannot affect an invocation that never reads it.
     *
     * @return array<string, string|false>
     */
    private function environment(?string $token): array
    {
        return [
            // Git configuration: this process's options and the clone's own
            // config, and nothing else.
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_COUNT' => false,
            'GIT_CONFIG_PARAMETERS' => false,

            // Nothing may stop to ask a human: these run under queue workers.
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ASKPASS' => false,
            'SSH_ASKPASS' => false,
            'GH_PROMPT_DISABLED' => '1',
            'GH_NO_UPDATE_NOTIFIER' => '1',
            'NO_COLOR' => '1',

            // The credential, for the one subprocess that needs it.
            'GH_TOKEN' => $token ?? false,
            'GITHUB_TOKEN' => false,
        ];
    }

    /** Seconds any single Git operation may take. */
    private function timeout(): int
    {
        return (int) config('factory.git.timeout');
    }
}
