<?php

namespace App\Console\Commands;

use App\Models\Repository;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Console\Command;

/**
 * Acquire a registered repository's source into a fresh workspace.
 *
 * This is an administrative diagnostic: it answers "can the Factory actually
 * get this repository's source with the credential we registered for it, and
 * at the reference we asked for?" — the question registration cannot answer,
 * because registration only proves that a token can read metadata.
 *
 * It calls the same Workspace Manager that onboarding and execution will call,
 * which is the point: a checkout that works here is a checkout that will work
 * there. It is not an execution entry point, it provisions no development
 * environment, and it is reachable from a terminal only. Workspace allocation
 * is deliberately absent from the HTTP intake API.
 *
 * Registered-but-disabled repositories are supported on purpose. Repository
 * verification has to acquire a repository's source before anything can decide
 * whether to enable it, and nothing here enables anything.
 */
class CheckoutWorkspace extends Command
{
    protected $signature = 'factory:workspace:checkout
        {repository : The internal repository identifier}
        {--ref= : A branch, tag or full commit ID; the registered default branch when omitted}';

    protected $description = 'Allocate a workspace and check out a registered repository into it';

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

        try {
            $workspace = $workspaces->checkout($repository, $reference === null ? null : (string) $reference);
        } catch (WorkspaceException $e) {
            return $this->reportFailure($repository, $e);
        }

        $this->components->info(sprintf('Checked out [%s].', $repository->name));

        $this->components->twoColumnDetail('Repository', $repository->name);
        $this->components->twoColumnDetail('Workspace', $workspace->id);
        $this->components->twoColumnDetail('Requested reference', $workspace->reference);
        $this->components->twoColumnDetail('Source commit', $workspace->commit);
        $this->components->twoColumnDetail('Working branch', $workspace->branch);

        // Paths are printed on their own lines rather than as a two-column
        // detail, which elides the left of a value too wide for the terminal.
        // Where the workspace is, is the one thing this command must never
        // make an operator guess at.
        $this->reportLocation($workspace->path, $workspace->repositoryPath);

        if (! $repository->enabled) {
            $this->components->warn(
                'This repository is registered but not enabled. Acquiring its source does not enable it, and does not '
                    .'establish that its development environment builds or that its checks run.'
            );
        }

        $this->components->warn(
            'This is a source checkout, not a prepared development environment. No dev container was provisioned, no '
                .'dependencies were installed and no submodules were initialised.'
        );

        return self::SUCCESS;
    }

    /** Print the workspace's whereabouts, unabridged. */
    private function reportLocation(string $path, ?string $repositoryPath = null): void
    {
        $this->newLine();
        $this->line('  <fg=gray>Location</> '.$path);

        if ($repositoryPath !== null) {
            $this->line('  <fg=gray>Checkout</> '.$repositoryPath);
        }

        $this->newLine();
    }

    /**
     * Explain a failed preparation, and say where the remains are.
     *
     * The message is the one the Workspace Manager wrote; no subprocess output
     * and no credential ever reaches the terminal through here. A workspace
     * that was allocated before the failure is reported rather than removed:
     * it is kept for inspection, and removing it is the operator's call.
     */
    private function reportFailure(Repository $repository, WorkspaceException $e): int
    {
        $this->components->error(sprintf('Could not check out [%s]. %s', $repository->name, $e->getMessage()));

        if ($e->workspaceId !== null) {
            $this->components->twoColumnDetail('Workspace', $e->workspaceId);
            $this->reportLocation((string) $e->workspacePath);
            $this->components->warn(
                'The workspace above was kept as it is, for inspection. Nothing was retried, repaired or removed; '
                    .'delete it yourself once you are sure no process is using it.'
            );
        }

        return self::FAILURE;
    }
}
