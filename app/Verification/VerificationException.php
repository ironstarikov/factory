<?php

namespace App\Verification;

use App\Workspaces\WorkspaceException;
use RuntimeException;

/**
 * A repository that could not be verified.
 *
 * It carries three things and nothing more: which stage failed, the sentence
 * explaining it, and where whatever verification created is now. The last of
 * those is the whole of the recovery story — a failed verification preserves
 * its workspace, its container and its diagnostics, and reporting where they
 * are is what makes manual inspection possible.
 *
 * Messages are written here or taken verbatim from a WorkspaceException or a
 * GitHubException, both of which write their own. Nothing a Git, "gh", Docker
 * or Dev Container subprocess printed is interpolated into one: those commands
 * echo the URLs and headers they used, and a credential travelled with them.
 */
class VerificationException extends RuntimeException
{
    /** The workspace verification created, once it has one. */
    public ?string $workspaceId = null;

    public ?string $workspacePath = null;

    public ?string $repositoryPath = null;

    /** The development container, when one existed when the failure happened. */
    public ?string $containerId = null;

    /** Where sanitised subprocess output was retained, when any was. */
    public ?string $diagnosticsPath = null;

    /** A remote branch that may still exist, and the commit it was published at. */
    public ?string $remoteBranch = null;

    public ?string $remoteCommit = null;

    /**
     * Local or remote resources that are still there, each with the reason.
     *
     * @var array<int, string>
     */
    public array $retained = [];

    public function __construct(public readonly VerificationStage $stage, string $message)
    {
        parent::__construct($message);
    }

    /** A failure of the Factory's own, in a stage that was not a workspace operation. */
    public static function at(VerificationStage $stage, string $message): self
    {
        return new self($stage, $message);
    }

    /**
     * Re-raise a workspace failure as a verification failure.
     *
     * The stage comes from the Workspace Manager's own label when one is
     * available, so that a readiness failure is never reported as a build
     * failure. Callers that know better — publishing and cleanup are
     * verification's own operations, not preparation's — may say so.
     */
    public static function from(WorkspaceException $e, ?VerificationStage $stage = null): self
    {
        $exception = new self($stage ?? VerificationStage::fromWorkspacePhase($e->phase), $e->getMessage());

        $exception->workspaceId = $e->workspaceId;
        $exception->workspacePath = $e->workspacePath;
        $exception->repositoryPath = $e->repositoryPath;
        $exception->containerId = $e->containerId;
        $exception->diagnosticsPath = $e->diagnosticsPath;

        return $exception;
    }

    /** Say which workspace is still on disk, for an operator to go and read. */
    public function inWorkspace(?string $id, ?string $path, ?string $repositoryPath = null): self
    {
        $this->workspaceId ??= $id;
        $this->workspacePath ??= $path;
        $this->repositoryPath ??= $repositoryPath;

        return $this;
    }

    /** Say which container is still running, when one is. */
    public function withContainer(?string $containerId): self
    {
        $this->containerId ??= $containerId;

        return $this;
    }

    /** Say which remote branch may still exist, and at which commit. */
    public function withRemoteBranch(?string $branch, ?string $commit): self
    {
        $this->remoteBranch = $branch;
        $this->remoteCommit = $commit;

        return $this;
    }

    /**
     * Record resources that were deliberately not removed.
     *
     * @param  array<int, string>  $retained
     */
    public function retaining(array $retained): self
    {
        $this->retained = $retained;

        return $this;
    }

    /*
    |--------------------------------------------------------------------------
    | Verification's own failures
    |--------------------------------------------------------------------------
    */

    public static function registrationChanged(string $repository): self
    {
        return self::at(VerificationStage::Persistence, sprintf(
            'The registration of [%s] changed while it was being verified, so the result describes a repository, a '
                .'credential or a source location that is no longer the registered one. Nothing was recorded and '
                .'nothing was enabled. Verify it again.',
            $repository,
        ));
    }

    public static function notRecorded(string $repository): self
    {
        return self::at(VerificationStage::Persistence, sprintf(
            'The verification of [%s] completed but could not be recorded, because the registration changed between '
                .'the last check and the write. Nothing was recorded and nothing was enabled. Verify it again.',
            $repository,
        ));
    }

    public static function resourcesRetained(string $repository): self
    {
        return self::at(VerificationStage::ResourceCleanup, sprintf(
            'Verification of [%s] succeeded, but the resources it created could not all be released, so it was not '
                .'recorded as successful. The resources listed below are still there; remove them yourself, by their '
                .'exact identifiers, once you have established that nothing else uses them.',
            $repository,
        ));
    }
}
