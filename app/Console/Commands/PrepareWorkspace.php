<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Console\Command;

/**
 * Acquire a registered repository's source and provision its development
 * environment.
 *
 * This is the administrative question that a source checkout cannot answer:
 * not "can the Factory read this repository?" but "can the Factory work on
 * it?" — whether the repository's own Dev Container definition builds, whether
 * its preparation hooks complete, and whether what comes out is something
 * commands can actually run in.
 *
 * It calls the same Workspace Manager operation that onboarding and execution
 * will call, which is the point: an environment that prepares here is one that
 * will prepare there. It is not an execution entry point, it runs no strategy,
 * and it is reachable from a terminal only.
 *
 * The environment is deliberately left running. An operator who has just
 * prepared one wants to look inside it; releasing it is a separate, explicit
 * act — "php artisan factory:workspace:release".
 *
 * Registered-but-disabled repositories are supported on purpose, and nothing
 * here enables anything. Repository verification has to prepare a repository's
 * environment before anything can decide whether to enable it.
 */
class PrepareWorkspace extends Command
{
    protected $signature = 'factory:workspace:prepare
        {repository : The internal repository identifier}
        {--ref= : A branch, tag or full commit ID; the registered default branch when omitted}';

    protected $description = 'Check out a registered repository and provision its development environment';

    public function handle(WorkspaceManager $workspaces): int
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

        $reference = $this->option('ref');

        $this->components->info(sprintf(
            'Preparing [%s]. Provisioning a development environment can take several minutes.',
            $repository->name,
        ));

        try {
            $prepared = $workspaces->prepare($repository, $reference === null ? null : (string) $reference);
        } catch (WorkspaceException $e) {
            return $this->reportFailure($repository, $e, $workspaces->diagnosticsPath());
        }

        return $this->report($repository, $prepared);
    }

    /** Everything an operator needs to find, use and later release what was prepared. */
    private function report(Repository $repository, PreparedWorkspace $prepared): int
    {
        $workspace = $prepared->workspace;

        $this->components->info(sprintf('Prepared [%s].', $repository->name));

        $this->components->twoColumnDetail('Repository', $repository->name);
        $this->components->twoColumnDetail('Workspace', $workspace->id);
        $this->components->twoColumnDetail('Source commit', $workspace->commit);
        $this->components->twoColumnDetail('Working branch', $workspace->branch);
        $this->components->twoColumnDetail('Container', $prepared->shortContainerId());
        $this->components->twoColumnDetail('Development user', $prepared->remoteUser);

        // Paths are printed on their own lines rather than as two-column
        // details, which elide the left of a value too wide for the terminal.
        $this->newLine();
        $this->line('  <fg=gray>Host workspace</>      '.$workspace->path);
        $this->line('  <fg=gray>Host checkout</>       '.$workspace->repositoryPath);
        $this->line('  <fg=gray>Container workspace</> '.$prepared->containerWorkspaceFolder);
        $this->newLine();

        $this->components->twoColumnDetail('<fg=green>Environment readiness</>', '<fg=green>verified</>');

        foreach ($prepared->readiness as $check) {
            $this->line('  <fg=green>✓</> '.$check);
        }

        $this->newLine();
        $this->components->twoColumnDetail('Run a command', sprintf(
            'devcontainer exec --workspace-folder %s --id-label %s=%s -- <command>',
            $workspace->repositoryPath,
            DevContainers::WORKSPACE_LABEL,
            $workspace->id,
        ));
        $this->components->twoColumnDetail('Release it', 'php artisan factory:workspace:release '.$workspace->id);

        if (! $repository->enabled) {
            $this->components->warn(
                'This repository is registered but not enabled. Preparing its environment does not enable it, and does '
                    .'not establish that its checks pass or that the Factory may publish to it.'
            );
        }

        $this->components->warn(
            'The environment is still running, and nothing releases it on its own. Its container is labelled with the '
                .'workspace identifier above; release it when you are finished with it.'
        );

        return self::SUCCESS;
    }

    /**
     * Explain a failed preparation, and say where the remains are.
     *
     * The message is the one the Workspace Manager wrote; no subprocess output
     * and no credential reaches the terminal through here. Whatever was
     * created — the workspace, the checkout, a container that came up and then
     * failed verification — is reported rather than removed, because an
     * environment that failed is the only evidence of why.
     */
    private function reportFailure(Repository $repository, WorkspaceException $e, ?string $diagnostics): int
    {
        $this->components->error(sprintf('Could not prepare [%s]. %s', $repository->name, $e->getMessage()));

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

            if ($diagnostics !== null) {
                $this->line('  <fg=gray>Diagnostics</>         '.$diagnostics);
            }

            $this->newLine();
            $this->components->warn(
                'Everything above was kept as it is, for inspection. Nothing was rebuilt, retried, repaired or removed. '
                    .'Release any container yourself with "php artisan factory:workspace:release '.$e->workspaceId.'", and '
                    .'delete the workspace directory once you are sure no process is using it.'
            );
        }

        return self::FAILURE;
    }
}
