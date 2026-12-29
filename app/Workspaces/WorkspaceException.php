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

    /**
     * Record which allocated workspace the failure happened in.
     *
     * Failed workspaces are kept, so saying where one is is the difference
     * between a report an operator can act on and one they cannot.
     */
    public function inWorkspace(string $id, string $path): self
    {
        $this->workspaceId = $id;
        $this->workspacePath = $path;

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
            'The repository registered as [%s] is now called [%s] on GitHub. Re-register it under its current name; '
                .'the Factory never synchronises repository metadata on its own.',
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
}
