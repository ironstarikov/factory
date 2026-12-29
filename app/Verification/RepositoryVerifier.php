<?php

namespace App\Verification;

use App\GitHub\GitHub;
use App\GitHub\GitHubException;
use App\Models\Repository;
use App\Workspaces\EnvironmentRelease;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Support\Carbon;

/**
 * The Factory's one way of establishing that it can actually work on a
 * registered repository.
 *
 * Registration proves that a credential can read a repository's metadata.
 * Verification proves the rest, by doing it: acquiring the source, publishing
 * the Factory's own branch to the remote and removing it again, reading the
 * repository's pull requests, building the development environment the
 * repository declares, and then releasing everything it created. Only a
 * repository that has done all of that may be enabled.
 *
 * Three decisions shape it:
 *
 * - **It performs the real operations.** A dry-run push does not establish
 *   write access, a readable repository is not a buildable one, and a
 *   credential that lists metadata may be unable to do anything else. Every
 *   stage either happens for real or is not claimed.
 * - **It owns no knowledge of its own.** Source acquisition, the Development
 *   Environment Contract, provisioning, readiness and environment release all
 *   belong to the Workspace Manager, and GitHub access belongs to the GitHub
 *   service. This class is the order those are performed in, the two Git
 *   operations publishing needs, and the decision of what may be recorded.
 * - **It is a concrete sequence, not a framework.** There is no check
 *   registry, no pluggable stage, no verification history and no health score:
 *   a repository is verified at one revision, or it is not.
 *
 * Nothing here involves AI, and nothing here runs the repository's tests. The
 * Factory exists to work on defective software, so an application whose suite
 * fails must still verify.
 */
class RepositoryVerifier
{
    public function __construct(
        private readonly WorkspaceManager $workspaces,
        private readonly GitHub $github,
    ) {}

    /**
     * Verify one registered repository, and optionally enable it.
     *
     * Disabled repositories are the normal case: verification is what a
     * repository has to pass *before* it may be enabled, so refusing to verify
     * a disabled one would make onboarding impossible.
     *
     * @param  Repository  $repository  An existing registered repository, enabled or not.
     * @param  bool  $enable  Enable it, if and only if this verification passes in full.
     *
     * @throws VerificationException
     */
    public function verify(Repository $repository, bool $enable = false): Verification
    {
        // What the repository was when verification started. Everything below
        // is performed against this registration, and the result is recorded
        // only if it is still the registration at the end.
        $registration = $this->registration($repository);

        $workspace = $this->acquire($repository);

        try {
            // Publishing comes before anything the repository owns is
            // executed. A repository the Factory may not write to cannot be
            // worked on at all, and establishing that costs seconds, whereas
            // building a development environment can cost half an hour.
            $this->publish($repository, $workspace);

            $pullRequests = $this->readPullRequests($repository);

            $prepared = $this->provision($workspace);

            $release = $this->cleanUp($repository, $workspace, $prepared);
        } catch (VerificationException $e) {
            // Everything that was created is kept exactly as it is: the
            // checkout, its working branch, the container and the retained
            // diagnostics are the only evidence of why this failed.
            throw $e->inWorkspace($workspace->id, $workspace->path, $workspace->repositoryPath);
        }

        return $this->record($repository, $registration, $workspace, $prepared, $pullRequests, $release, $enable);
    }

    /*
    |--------------------------------------------------------------------------
    | Source acquisition
    |--------------------------------------------------------------------------
    */

    /**
     * Acquire the registered default branch, through the Workspace Manager.
     *
     * No reference is passed: verification is about the repository as it is
     * registered, which means its registered default branch and the exact
     * commit that resolves to right now. The Workspace Manager confirms the
     * repository's identity with GitHub before it clones, so repository access
     * is established here rather than asked separately.
     *
     * @throws VerificationException
     */
    private function acquire(Repository $repository): Workspace
    {
        try {
            return $this->workspaces->checkout($repository);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing
    |--------------------------------------------------------------------------
    |
    | Three operations against the remote, in order: create the workspace's own
    | branch, read it back, delete it again. The branch is the unique one the
    | workspace already has — named after its ULID — so nothing is invented for
    | this, no commit is created to have something to push, and no file is
    | modified. The default branch is never a candidate: the Workspace Manager
    | will only ever push a branch it derived from a workspace identifier.
    |
    */

    /** @throws VerificationException */
    private function publish(Repository $repository, Workspace $workspace): void
    {
        try {
            $this->workspaces->publish($repository, $workspace);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e, VerificationStage::BranchPublishing)
                ->withRemoteBranch($workspace->branch, $workspace->commit);
        }

        try {
            $published = $this->workspaces->confirmPublished($repository, $workspace);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e, VerificationStage::BranchVerification)
                ->withRemoteBranch($workspace->branch, $workspace->commit);
        }

        // Removed immediately, rather than after the environment has been
        // built: a verification branch that lingers for the length of a
        // container build is a branch somebody's automation has half an hour
        // to react to.
        try {
            $this->workspaces->unpublish($repository, $workspace, $published);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e, VerificationStage::BranchCleanup)
                ->withRemoteBranch($workspace->branch, $published);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pull request access
    |--------------------------------------------------------------------------
    */

    /**
     * Establish that the credential may read this repository's pull requests.
     *
     * Read access only, and deliberately so. The Factory's eventual output is
     * a pull request, but verification never creates, updates, closes or
     * merges one: those are separate GitHub permissions, they cannot be
     * inferred from a successful branch push, and exercising them would mean
     * leaving real pull requests on a repository that has not yet been
     * onboarded. Whether a merge is authorised at all is a decision for the
     * strategies that will perform it.
     *
     * @throws VerificationException
     */
    private function readPullRequests(Repository $repository): int
    {
        try {
            return $this->github->pullRequests($repository->name, (string) $repository->accessToken());
        } catch (GitHubException $e) {
            throw VerificationException::at(VerificationStage::PullRequestAccess, $e->getMessage());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The development environment
    |--------------------------------------------------------------------------
    */

    /**
     * Provision the environment the repository declares, and verify readiness.
     *
     * Entirely the Workspace Manager's: the Dev Container contract check, the
     * build, the repository's own lifecycle hooks and the readiness checks are
     * all its. Nothing here installs a dependency, detects a language,
     * configures a service or interprets a framework, because all of that
     * knowledge belongs to the repository.
     *
     * What this establishes is that a complete development environment can be
     * prepared and used — not that the application in it builds, passes its
     * tests or works.
     *
     * @throws VerificationException
     */
    private function provision(Workspace $workspace): PreparedWorkspace
    {
        try {
            return $this->workspaces->provision($workspace);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Releasing what verification created
    |--------------------------------------------------------------------------
    |
    | A verification workspace is a temporary administrative one: it exists for
    | the length of the verification and nothing refers to it afterwards. It is
    | therefore removed, which is the one thing ordinary workspace release does
    | not do — and it is removed only on the success path, because a failed
    | verification's remains are the evidence.
    |
    */

    /** @throws VerificationException */
    private function cleanUp(Repository $repository, Workspace $workspace, PreparedWorkspace $prepared): EnvironmentRelease
    {
        // The remote is asked once more, rather than the deletion being taken
        // on trust: a verification that left a branch on someone's repository
        // has not cleaned up after itself.
        try {
            $this->workspaces->confirmUnpublished($repository, $workspace, $workspace->commit);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e, VerificationStage::BranchCleanup)
                ->withRemoteBranch($workspace->branch, $workspace->commit);
        }

        try {
            $release = $this->workspaces->release($workspace);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e, VerificationStage::ResourceCleanup)
                ->withContainer($prepared->containerId);
        }

        // Anything the release could not prove it owned is still running. The
        // verification is not recorded as successful while that is true.
        if ($release->retained !== []) {
            throw VerificationException::resourcesRetained($repository->name)->retaining($release->retained);
        }

        try {
            $this->workspaces->discard($workspace);
        } catch (WorkspaceException $e) {
            throw VerificationException::from($e, VerificationStage::ResourceCleanup);
        }

        return $release;
    }

    /*
    |--------------------------------------------------------------------------
    | Recording the result
    |--------------------------------------------------------------------------
    |
    | A verification describes one repository identity, one credential and one
    | source revision. If any of those changed while it was running — a
    | credential replaced, a registration corrected — then what was verified is
    | not what is registered, and recording it would be recording a claim about
    | something that no longer exists.
    |
    | No transaction is held open while cloning or provisioning: the check is
    | made at the end, and the write is one conditional UPDATE that re-states
    | it. A registration that changes between the two therefore cannot be
    | overwritten — the UPDATE simply matches nothing.
    |
    */

    /**
     * What the registration was when verification began.
     *
     * The credential is kept as a digest rather than as plaintext: this is
     * only ever used to answer "is it still the same one?", and a comparison
     * does not need the token itself.
     *
     * @return array<string, mixed>
     */
    private function registration(Repository $repository): array
    {
        return [
            'github_id' => $repository->github_id,
            'name' => $repository->name,
            'clone_url' => $repository->clone_url,
            'default_branch' => $repository->default_branch,
            // The stored string, not the Carbon instance: this is compared for
            // equality and bound into a WHERE clause, and both want exactly
            // what the database holds.
            'updated_at' => $repository->getRawOriginal('updated_at'),
            'credential' => hash('sha256', (string) $repository->accessToken()),
        ];
    }

    /**
     * Record the verification, and enable the repository if that was asked
     * for.
     *
     * Both happen in the same conditional write, so a repository can never be
     * enabled on the strength of a verification that was not itself recorded.
     * Enabling is never done on historical evidence: it follows this
     * verification or it does not happen.
     *
     * @param  array<string, mixed>  $registration
     *
     * @throws VerificationException
     */
    private function record(
        Repository $repository,
        array $registration,
        Workspace $workspace,
        PreparedWorkspace $prepared,
        int $pullRequests,
        EnvironmentRelease $release,
        bool $enable,
    ): Verification {
        $fresh = Repository::query()->whereKey($repository->getKey())->first();

        if ($fresh === null || $this->registration($fresh) !== $registration) {
            throw VerificationException::registrationChanged($repository->name);
        }

        $verifiedAt = Carbon::now();

        $written = Repository::query()
            ->whereKey($repository->getKey())
            ->where('github_id', $registration['github_id'])
            ->where('name', $registration['name'])
            ->where('clone_url', $registration['clone_url'])
            ->where('default_branch', $registration['default_branch'])
            // Optimistic concurrency, in the one place that needs it: any
            // other write to this registration — a replaced credential above
            // all — moves this timestamp and this update matches nothing.
            ->where('updated_at', $registration['updated_at'])
            ->update(array_merge([
                'verified_at' => $verifiedAt,
                'verified_commit' => $workspace->commit,
            ], $enable ? ['enabled' => true] : []));

        if ($written !== 1) {
            throw VerificationException::notRecorded($repository->name);
        }

        $repository->refresh();

        return new Verification(
            repositoryId: (string) $repository->getKey(),
            repositoryName: $repository->name,
            commit: $workspace->commit,
            verifiedAt: $verifiedAt,
            branch: $workspace->branch,
            pullRequests: $pullRequests,
            readiness: $prepared->readiness,
            release: $release,
            enabled: (bool) $repository->enabled,
        );
    }
}
