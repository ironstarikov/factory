<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Verification\RepositoryVerifier;
use App\Verification\Verification;
use App\Verification\VerificationException;
use App\Verification\VerificationStage;
use Illuminate\Console\Command;

/**
 * Verify that the Factory can actually work on a registered repository, and
 * optionally enable it.
 *
 * The administrative half of onboarding. Registration records a repository and
 * proves that its credential can read metadata; this performs the operations
 * the Factory will really need — acquire the source, publish and remove its own
 * branch, read pull requests, build and use the repository's own development
 * environment — and records the result when all of them succeed.
 *
 * It is a thin shell over App\Verification\RepositoryVerifier: everything it
 * knows is the order of the stages it prints and what an administrator is told
 * about each. Enabling is a separate, explicit request, and is granted only on
 * the strength of the verification this invocation just completed.
 */
class VerifyRepository extends Command
{
    protected $signature = 'factory:repository:verify
        {repository : The internal repository identifier}
        {--enable : Enable the repository if, and only if, this verification succeeds}';

    protected $description = 'Verify that the Factory can acquire, publish to and build a registered repository';

    public function handle(RepositoryVerifier $verifier): int
    {
        $id = (string) $this->argument('repository');

        $repository = Repository::query()->whereKey($id)->first();

        if ($repository === null) {
            $this->components->error(sprintf(
                'No repository is registered with the internal identifier [%s]. Run "php artisan factory:repository:list" to see the registry.',
                $id,
            ));

            return self::FAILURE;
        }

        $this->announce($repository);

        try {
            $verification = $verifier->verify($repository, (bool) $this->option('enable'));
        } catch (VerificationException $e) {
            return $this->reportFailure($repository, $e);
        }

        return $this->report($repository, $verification);
    }

    /**
     * Say what verification is about to do before it does it.
     *
     * The temporary remote branch is disclosed deliberately. Pushing a branch
     * is a visible event on someone's repository: it can start a workflow,
     * notify a watcher, or trip a ruleset, and an administrator should know
     * that before the push rather than afterwards.
     */
    private function announce(Repository $repository): void
    {
        $this->components->info(sprintf(
            'Verifying [%s]. Provisioning a development environment can take several minutes.',
            $repository->name,
        ));

        $this->components->warn(
            'Verification creates a temporary branch on the GitHub repository and deletes it again. Repository '
                .'automation — Actions workflows triggered by branch creation or deletion, webhooks, branch '
                .'notifications — may react to both. Nothing is committed, no file is changed, no pull request is '
                .'created, and the default branch is never written to.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Success
    |--------------------------------------------------------------------------
    */

    private function report(Repository $repository, Verification $verification): int
    {
        $this->components->info(sprintf('Verified [%s].', $verification->repositoryName));

        $this->components->twoColumnDetail('Repository', $verification->repositoryName);
        $this->components->twoColumnDetail('Verified commit', $verification->commit);
        $this->components->twoColumnDetail('Verified at', $verification->verifiedAt->toDateTimeString());

        $this->newLine();

        $this->passed(VerificationStage::SourceAcquisition, 'the registered default branch was cloned and resolved');
        $this->passed(VerificationStage::BranchPublishing, sprintf(
            'the branch [%s] was created on the remote at the verified commit',
            $verification->branch,
        ));
        $this->passed(VerificationStage::BranchCleanup, 'the temporary remote branch was deleted and confirmed gone');
        $this->passed(VerificationStage::PullRequestAccess, sprintf(
            'pull requests are readable (%d on the first page; none were created, updated or merged)',
            $verification->pullRequests,
        ));
        $this->passed(
            VerificationStage::EnvironmentProvisioning,
            'the repository\'s own Dev Container definition was built and prepared',
        );
        $this->passed(VerificationStage::WorkspaceReadiness, sprintf(
            '%d readiness checks passed',
            count($verification->readiness),
        ));
        $this->passed(VerificationStage::ResourceCleanup, $this->describeCleanup($verification));

        $this->newLine();
        $this->components->twoColumnDetail(
            'Repository state',
            $verification->enabled ? '<fg=green>enabled</>' : '<fg=yellow>disabled</>',
        );

        if (! $verification->enabled) {
            $this->components->info(sprintf(
                'The enabled state was left as it was. Enable it with: php artisan factory:repository:verify %s --enable',
                $verification->repositoryId,
            ));
        }

        $this->components->warn(
            'This establishes compatibility at commit '.$verification->commit.', with the credential registered now. '
                .'It is not a permanent guarantee: re-verify after replacing a credential, and after changes to the '
                .'repository\'s development environment. Read access to pull requests was verified; permission to '
                .'create, update or merge them was not, and cannot be inferred from the branch push.'
        );

        return self::SUCCESS;
    }

    private function passed(VerificationStage $stage, string $detail): void
    {
        $this->components->twoColumnDetail($stage->label(), '<fg=green>passed</>');
        $this->line('  <fg=green>✓</> '.$detail);
    }

    private function describeCleanup(Verification $verification): string
    {
        $containers = count($verification->release->containers);

        return sprintf(
            '%s released, and the verification workspace was removed',
            $containers === 1 ? '1 container was' : $containers.' containers were',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Failure
    |--------------------------------------------------------------------------
    */

    /**
     * Explain a failed verification, and say what is left where.
     *
     * The message is the one the service wrote; no subprocess output and no
     * credential reaches the terminal through here. Nothing is disabled, no
     * previous verification is overwritten, and nothing that was created is
     * removed: a failed verification's remains are the evidence of why.
     */
    private function reportFailure(Repository $repository, VerificationException $e): int
    {
        $this->components->error(sprintf(
            'Could not verify [%s]. %s failed: %s',
            $repository->name,
            $e->stage->label(),
            $e->getMessage(),
        ));

        $this->components->twoColumnDetail('Failed stage', $e->stage->label());

        if ($e->remoteBranch !== null) {
            $this->components->twoColumnDetail('Remote branch', $e->remoteBranch);
            $this->components->twoColumnDetail('Expected commit', (string) $e->remoteCommit);
        }

        if ($e->workspaceId !== null) {
            $this->components->twoColumnDetail('Workspace', $e->workspaceId);

            if ($e->containerId !== null) {
                $this->components->twoColumnDetail('Container', substr($e->containerId, 0, 12));
            }

            $this->newLine();
            $this->line('  <fg=gray>Host workspace</>      '.$e->workspacePath);

            if ($e->repositoryPath !== null) {
                $this->line('  <fg=gray>Host checkout</>       '.$e->repositoryPath);
            }

            if ($e->diagnosticsPath !== null) {
                $this->line('  <fg=gray>Diagnostics</>         '.$e->diagnosticsPath);
            }

            $this->newLine();
            $this->components->warn(
                'The workspace above was kept for inspection. Nothing was rebuilt, retried or repaired. Release any '
                    .'container with "php artisan factory:workspace:release '.$e->workspaceId.'", then delete the '
                    .'workspace directory once you are sure no process is using it.'
            );
        }

        if ($e->retained !== []) {
            $this->components->warn('These resources were preserved and are still present:');

            foreach ($e->retained as $resource) {
                $this->line('  <fg=yellow>•</> '.$resource);
            }
        }

        if ($e->remoteBranch !== null) {
            $this->components->warn(
                'Check the remote for the branch named above before verifying again. The Factory never deletes a '
                    .'remote branch it cannot prove it published at the exact commit reported here.'
            );
        }

        $this->components->warn(sprintf(
            'Nothing was recorded. %s and the repository is still %s.',
            $repository->hasBeenVerified()
                ? 'The previous successful verification is unchanged'
                : 'This repository has still never been verified',
            $repository->enabled ? 'enabled' : 'disabled',
        ));

        return self::FAILURE;
    }
}
