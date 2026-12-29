<?php

namespace App\Workspaces;

use RuntimeException;

/**
 * A workspace that could not be prepared.
 *
 * One class, one named constructor per way preparation fails. That list is
 * short and closed on purpose: it is not a hierarchy, there are no subclasses
 * to catch selectively, and there is no failure-reporting framework behind it.
 * What a caller needs is a sentence it can show an administrator and, when the
 * workspace directory already existed, where to go and look.
 *
 * Every message is written here in full. Nothing a Git or "gh" subprocess
 * printed is ever interpolated into one: those commands echo the URLs and
 * headers they used, and the credential travelled with them. Failures are
 * classified by how the command failed, never quoted from what it said.
 */
class WorkspaceException extends RuntimeException
{
    /** The workspace this failed in, once one has been allocated. */
    public ?string $workspaceId = null;

    /** Where that workspace is, so an operator can inspect what was left behind. */
    public ?string $workspacePath = null;

    /** The source checkout inside it, which is what dev container tooling is pointed at. */
    public ?string $repositoryPath = null;

    /** The development container, when one was created before the failure. */
    public ?string $containerId = null;

    /** Where sanitised subprocess output was retained, when any was worth keeping. */
    public ?string $diagnosticsPath = null;

    /**
     * Which part of workspace preparation this failure happened in.
     *
     * A coarse label — "repository-access", "source-acquisition",
     * "environment", "readiness", "release" — and deliberately not a taxonomy
     * of every named constructor below. It exists because repository
     * verification has to report *which stage* failed, and the alternative is
     * reading sentences meant for humans. It is set once, by whichever
     * operation was in progress, and never overwritten.
     */
    public ?string $phase = null;

    /**
     * Record which allocated workspace the failure happened in.
     *
     * Failed workspaces are kept, so saying where one is is the difference
     * between a report an operator can act on and one they cannot.
     */
    public function inWorkspace(string $id, string $path, ?string $repositoryPath = null): self
    {
        $this->workspaceId = $id;
        $this->workspacePath = $path;
        $this->repositoryPath = $repositoryPath;

        return $this;
    }

    /**
     * Record the development container the failure concerns, if one exists.
     *
     * A failed environment is preserved, so naming the container is what lets
     * an operator inspect it — and, once they have, release it deliberately.
     */
    public function withContainer(?string $containerId): self
    {
        $this->containerId = $containerId;

        return $this;
    }

    /**
     * Record which part of preparation was in progress, unless one is known.
     *
     * First writer wins: the operation closest to the failure is the one that
     * knows what it was doing, and an outer handler must not relabel it.
     */
    public function during(string $phase): self
    {
        $this->phase ??= $phase;

        return $this;
    }

    /** Record where the subprocess output behind this failure was retained. */
    public function withDiagnostics(?string $path): self
    {
        $this->diagnosticsPath = $path;

        return $this;
    }

    /*
    |--------------------------------------------------------------------------
    | Repository identity and credentials
    |--------------------------------------------------------------------------
    */

    public static function missingCredentials(string $repository): self
    {
        return new self(sprintf(
            'No credential is stored for [%s]. Supply one with "php artisan factory:repository:credentials".',
            $repository,
        ));
    }

    public static function identityNotConfirmed(string $repository, string $because): self
    {
        return new self(sprintf(
            'The registered identity of [%s] could not be confirmed with GitHub. %s',
            $repository,
            $because,
        ));
    }

    public static function identityMismatch(string $repository, int $registered, int $actual): self
    {
        return new self(sprintf(
            'GitHub repository [%s] now has ID %d, but it is registered here as %d. The repository has been replaced, '
                .'transferred or re-created, so the registered credential may no longer belong to it. Review the registration; '
                .'the Factory never synchronises repository metadata on its own.',
            $repository,
            $actual,
            $registered,
        ));
    }

    public static function renamed(string $registered, string $actual): self
    {
        return new self(sprintf(
            'The repository registered as [%s] is now called [%s] on GitHub. Registering it again will not repair this: '
                .'"php artisan factory:repository:add" is inert for a repository that is already registered, so the stored '
                .'name, credential and state are kept as they are. The Factory never synchronises repository metadata on '
                .'its own, and correcting a registration whose identity has moved is an administrative decision.',
            $registered,
            $actual,
        ));
    }

    public static function sourceLocationChanged(string $repository): self
    {
        return new self(sprintf(
            'GitHub reports a different clone URL for [%s] than the one registered here. The registered source location '
                .'is no longer authoritative, so nothing was cloned.',
            $repository,
        ));
    }

    public static function unsafeCloneUrl(string $repository): self
    {
        return new self(sprintf(
            'The registered clone URL for [%s] is not the canonical credential-free HTTPS GitHub URL for that repository, '
                .'so it was refused. Expected "%s".',
            $repository,
            'https://github.com/'.$repository.'.git',
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Workspace root and allocation
    |--------------------------------------------------------------------------
    */

    public static function workspaceRootNotAbsolute(string $root): self
    {
        return new self(sprintf(
            'The configured workspace root [%s] is not an absolute path. Set FACTORY_WORKSPACE_ROOT to an absolute path.',
            $root,
        ));
    }

    public static function workspaceRootMissing(string $root): self
    {
        return new self(sprintf(
            'The configured workspace root [%s] does not exist. Create it as the sysadmin and give it to the Factory '
                .'identity; the Factory never creates or repairs it.',
            $root,
        ));
    }

    public static function workspaceRootNotADirectory(string $root): self
    {
        return new self(sprintf('The configured workspace root [%s] is not a directory.', $root));
    }

    public static function workspaceRootNotWritable(string $root): self
    {
        return new self(sprintf(
            'The workspace root [%s] is not writable by this identity. Check its owner and mode.',
            $root,
        ));
    }

    public static function workspaceExists(string $path): self
    {
        return new self(sprintf(
            'The workspace directory [%s] already exists. Nothing was reused or overwritten.',
            $path,
        ));
    }

    public static function allocationFailed(string $path): self
    {
        return new self(sprintf('The workspace directory [%s] could not be created.', $path));
    }

    /*
    |--------------------------------------------------------------------------
    | Source acquisition
    |--------------------------------------------------------------------------
    */

    public static function gitMissing(): self
    {
        return new self('Git is not installed, or is not on the PATH of this process.');
    }

    public static function authenticationFailed(string $repository): self
    {
        return new self(sprintf(
            'GitHub rejected the registered credential for [%s] during the clone. Check that the token is current and '
                .'grants "Contents: Read" for that repository.',
            $repository,
        ));
    }

    public static function cloneFailed(string $repository): self
    {
        return new self(sprintf('The repository [%s] could not be cloned.', $repository));
    }

    public static function timedOut(string $operation, int $seconds): self
    {
        return new self(sprintf(
            '%s did not finish within %d seconds. Raise FACTORY_GIT_TIMEOUT if the repository is genuinely this large.',
            $operation,
            $seconds,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Reference resolution and the working branch
    |--------------------------------------------------------------------------
    */

    public static function invalidReference(string $reference): self
    {
        return new self(sprintf(
            'The Git reference [%s] is not a usable branch name, tag name or full commit ID. References may contain '
                .'letters, digits, dots, hyphens, underscores and slashes, and must begin with a letter or a digit; '
                .'revision expressions are not accepted.',
            $reference,
        ));
    }

    public static function referenceNotFound(string $reference): self
    {
        return new self(sprintf(
            'No branch, tag or commit [%s] exists in the cloned repository. Nothing was checked out, and the default '
                .'branch was deliberately not used instead.',
            $reference,
        ));
    }

    public static function ambiguousReference(string $reference): self
    {
        return new self(sprintf(
            'The reference [%s] is both a branch and a tag in this repository, and they point at different commits. '
                .'Ask for one of them explicitly, as "refs/heads/…" or "refs/tags/…" is not supported here.',
            $reference,
        ));
    }

    public static function branchCreationFailed(string $branch): self
    {
        return new self(sprintf('The working branch [%s] could not be created.', $branch));
    }

    public static function checkoutNotUsable(string $because): self
    {
        return new self(sprintf('The prepared checkout did not verify: %s.', $because));
    }

    /*
    |--------------------------------------------------------------------------
    | The development environment contract
    |--------------------------------------------------------------------------
    */

    public static function missingDevContainerDefinition(string $relative): self
    {
        return new self(sprintf(
            'The acquired checkout has no [%s]. A repository the Factory can work on declares its own development '
                .'environment: the Factory installs no language runtimes, dependencies or services of its own.',
            $relative,
        ));
    }

    public static function unreadableDevContainerDefinition(string $relative): self
    {
        return new self(sprintf(
            'The Dev Container definition [%s] exists but could not be read by this identity.',
            $relative,
        ));
    }

    public static function definitionOutsideWorkspace(string $relative): self
    {
        return new self(sprintf(
            'The Dev Container definition [%s] resolves to a path outside the acquired checkout, so it was refused. '
                .'Only a definition the Factory itself acquired is provisioned.',
            $relative,
        ));
    }

    public static function invalidConfiguration(string $because): self
    {
        return new self(sprintf(
            'The repository\'s Dev Container definition could not be used: %s. It must be a valid Dev Container '
                .'definition — JSON with comments is accepted — naming an image, a Dockerfile or a Docker Compose service.',
            $because,
        ));
    }

    public static function unsupportedConfiguration(string $because): self
    {
        return new self(sprintf(
            'The repository\'s Dev Container definition is outside the Development Environment Contract: %s. Nothing '
                .'was built.',
            $because,
        ));
    }

    public static function unsupportedEnvironment(string $because): self
    {
        return new self(sprintf(
            'The development environment that was created is outside the Development Environment Contract: %s. It was '
                .'left in place for inspection and has not been released.',
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Environment provisioning
    |--------------------------------------------------------------------------
    */

    public static function devContainerCliMissing(): self
    {
        return new self(
            'The Dev Container CLI (devcontainer) is not installed, or is not on the PATH of this process. Install it '
                .'with "npm install -g @devcontainers/cli" and confirm it with "php artisan factory:doctor".'
        );
    }

    public static function dockerMissing(): self
    {
        return new self('Docker is not installed, or is not on the PATH of this process.');
    }

    public static function dockerDaemonUnavailable(): self
    {
        return new self(
            'The Docker daemon is not reachable by this identity. Start Docker and confirm that the identity running '
                .'the Factory may use its socket; "php artisan factory:doctor" reports both.'
        );
    }

    public static function buildFailed(): self
    {
        return new self(
            'The development environment\'s container image could not be built. The build is the repository\'s own — '
                .'its Dockerfile, features or Compose services — and nothing was rebuilt or retried. Read the retained '
                .'provisioning diagnostics reported below.'
        );
    }

    public static function environmentPreparationFailed(): self
    {
        return new self(
            'The repository\'s own environment preparation failed, so the development environment is not ready. The '
                .'lifecycle hooks in its Dev Container definition are where dependencies, configuration and development '
                .'services are installed; the Factory runs them and does not substitute for them. Read the retained '
                .'provisioning diagnostics reported below.'
        );
    }

    public static function provisioningFailed(): self
    {
        return new self(
            'The development environment could not be provisioned. Read the retained provisioning diagnostics reported '
                .'below; nothing was rebuilt, replaced or retried.'
        );
    }

    public static function invalidProvisioningResponse(string $because): self
    {
        return new self(sprintf(
            'The Dev Container CLI reported success but %s, so the result was refused. No development environment is '
                .'considered prepared.',
            $because,
        ));
    }

    public static function containerNotRunning(string $containerId): self
    {
        return new self(sprintf(
            'The development container %s is not running, so the environment is not prepared. A container existing is '
                .'not a prepared environment.',
            substr($containerId, 0, 12),
        ));
    }

    public static function containerIdentityNotConfirmed(string $because): self
    {
        return new self(sprintf(
            'The development container could not be confirmed as this workspace\'s: %s. Nothing was removed.',
            $because,
        ));
    }

    public static function readinessCheckFailed(string $because): self
    {
        return new self(sprintf(
            'The development environment came up but did not pass readiness verification: %s. It was left running for '
                .'inspection, and no prepared workspace was returned.',
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Development commands
    |--------------------------------------------------------------------------
    */

    public static function invalidCommand(): self
    {
        return new self(
            'A development command must be a non-empty list of non-empty arguments. Commands are passed to the '
                .'development environment as argument arrays, never as host shell strings.'
        );
    }

    public static function commandExecutionFailed(string $because): self
    {
        return new self(sprintf(
            'A development command could not be run inside the prepared environment: %s. This is an infrastructure '
                .'failure, not a command result.',
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Environment release
    |--------------------------------------------------------------------------
    */

    public static function unknownWorkspace(string $workspaceId): self
    {
        return new self(sprintf(
            'No workspace [%s] exists under the configured workspace root. Release is addressed by workspace '
                .'identifier only; host paths and container identifiers are not accepted in its place.',
            $workspaceId,
        ));
    }

    public static function releaseFailed(string $because): self
    {
        return new self(sprintf(
            'The development environment could not be released: %s. The source checkout, its working branch and every '
                .'file in it are untouched.',
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing the working branch
    |--------------------------------------------------------------------------
    */

    public static function notAFactoryBranch(string $branch): self
    {
        return new self(sprintf(
            'Only a workspace\'s own Factory working branch may be published, and [%s] is not one. No other branch, '
                .'and in particular no default branch, is ever pushed.',
            $branch,
        ));
    }

    public static function branchNotAtCommit(string $branch): self
    {
        return new self(sprintf(
            'The working branch [%s] no longer points at the commit the workspace was prepared at, so nothing was '
                .'published.',
            $branch,
        ));
    }

    public static function publishRejected(string $branch): self
    {
        return new self(sprintf(
            'GitHub refused to create the remote branch [%s]. Either the registered credential may not write to this '
                .'repository — it needs "Contents: Read and write" — or a ruleset or branch protection forbids it, or '
                .'a branch of that name already exists on the remote. Nothing was forced, overwritten or retried.',
            $branch,
        ));
    }

    public static function branchAlreadyExisted(string $branch, string $commit): self
    {
        return new self(sprintf(
            'The remote already has a branch [%s] pointing at %s, so the push updated nothing and this verification '
                .'did not create it. A branch the Factory did not create is never claimed and never deleted. Establish '
                .'where that branch came from before verifying again.',
            $branch,
            $commit,
        ));
    }

    public static function publishUncertain(string $branch, string $commit): self
    {
        return new self(sprintf(
            'The push of the temporary verification branch [%s] at commit %s did not complete cleanly, and the remote '
                .'could not then be read to establish what happened. Check the remote for that branch and remove it '
                .'yourself if it is there; nothing was retried.',
            $branch,
            $commit,
        ));
    }

    public static function remoteNotReadable(string $branch): self
    {
        return new self(sprintf(
            'The remote could not be queried for the branch [%s], so what is published there is unknown.',
            $branch,
        ));
    }

    public static function publishedBranchMissing(string $branch): self
    {
        return new self(sprintf(
            'The push of [%s] reported success, but the remote has no such branch. Publishing is therefore not '
                .'established.',
            $branch,
        ));
    }

    public static function publishedBranchMismatch(string $branch, string $expected, string $actual): self
    {
        return new self(sprintf(
            'The remote branch [%s] points at %s, not at the %s this verification published. It was left exactly as '
                .'it is: a branch the Factory cannot prove it created is never deleted.',
            $branch,
            $actual,
            $expected,
        ));
    }

    public static function remoteBranchRemains(string $branch, string $commit): self
    {
        return new self(sprintf(
            'The temporary verification branch [%s], published at commit %s, could not be deleted and is still on the '
                .'remote. Delete it yourself once you have established why — "git push origin --delete %s" with a '
                .'credential that may write. Nothing was retried, and the verification was not recorded.',
            $branch,
            $commit,
            $branch,
        ));
    }

    public static function remoteBranchMoved(string $branch, string $commit): self
    {
        return new self(sprintf(
            'The temporary verification branch [%s] no longer points at the commit %s this verification published, so '
                .'it was deliberately not deleted: something else has written to it. Investigate it manually.',
            $branch,
            $commit,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Removing a workspace
    |--------------------------------------------------------------------------
    */

    public static function workspaceNotRemovable(string $because): self
    {
        return new self(sprintf('The workspace directory could not be removed: %s. Nothing was deleted.', $because));
    }

    public static function workspaceNotRemoved(string $path): self
    {
        return new self(sprintf(
            'The workspace directory [%s] could not be removed in full, and what is left of it is still on disk. '
                .'Check what holds it open and remove it yourself.',
            $path,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Timeouts
    |--------------------------------------------------------------------------
    */

    public static function operationTimedOut(string $operation, int $seconds, string $variable): self
    {
        return new self(sprintf(
            '%s did not finish within %d seconds. Raise %s if this environment legitimately takes this long; nothing '
                .'was retried.',
            $operation,
            $seconds,
            $variable,
        ));
    }
}
