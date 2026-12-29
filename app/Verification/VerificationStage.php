<?php

namespace App\Verification;

/**
 * The stages of repository verification, in the order they are performed.
 *
 * A closed list of the operations verification actually performs — not a
 * registry of pluggable checks, not an extension point, and not something a
 * repository can add to. It exists because "verification failed" is not a
 * diagnosis: an administrator needs to know whether GitHub refused the
 * credential, whether the push was rejected, whether the repository's own dev
 * container would not build, or whether everything worked and only the cleanup
 * did not.
 *
 * Adding a stage means adding an operation to the verification service, in
 * this file's order, and nothing else is configurable.
 */
enum VerificationStage: string
{
    case RepositoryAccess = 'repository-access';
    case SourceAcquisition = 'source-acquisition';
    case BranchPublishing = 'branch-publishing';
    case BranchVerification = 'branch-verification';
    case BranchCleanup = 'branch-cleanup';
    case PullRequestAccess = 'pull-request-access';
    case EnvironmentProvisioning = 'environment-provisioning';
    case WorkspaceReadiness = 'workspace-readiness';
    case ResourceCleanup = 'resource-cleanup';
    case Persistence = 'persistence';

    /** How the stage is named in a report an administrator reads. */
    public function label(): string
    {
        return match ($this) {
            self::RepositoryAccess => 'Repository access',
            self::SourceAcquisition => 'Source acquisition',
            self::BranchPublishing => 'Remote branch publishing',
            self::BranchVerification => 'Remote branch verification',
            self::BranchCleanup => 'Remote branch cleanup',
            self::PullRequestAccess => 'Pull request access',
            self::EnvironmentProvisioning => 'Development environment provisioning',
            self::WorkspaceReadiness => 'Workspace readiness',
            self::ResourceCleanup => 'Local resource cleanup',
            self::Persistence => 'Verification persistence',
        };
    }

    /**
     * The stage a workspace failure belongs to.
     *
     * The Workspace Manager labels its failures with the part of preparation
     * they happened in; this is the one place that translates those labels
     * into verification's own stages, so that no caller has to classify a
     * failure by reading its message.
     */
    public static function fromWorkspacePhase(?string $phase): self
    {
        return match ($phase) {
            'repository-access' => self::RepositoryAccess,
            'readiness' => self::WorkspaceReadiness,
            'environment' => self::EnvironmentProvisioning,
            'release' => self::ResourceCleanup,
            default => self::SourceAcquisition,
        };
    }
}
