<?php

namespace App\Console\Commands;

use App\Workspaces\EnvironmentRelease;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Illuminate\Console\Command;

/**
 * Release the container resources of one workspace's development environment.
 *
 * Deliberately minimal. It takes a workspace identifier and nothing else: not
 * a host path, not a container ID, not a name pattern. The identifier resolves
 * to a workspace directory under the configured root, and that path together
 * with the Factory's own identity label is what proves which Docker resources
 * belong to this workspace — which is how one Artisan invocation can safely
 * release what another provisioned, with no workspace database between them.
 *
 * It releases an *environment*, never a workspace. The source checkout, its
 * working branch, its local commits and every file the environment generated
 * survive, and the workspace directory is not deleted. Deleting that is a
 * separate, manual decision.
 *
 * Repeating it is safe: a workspace whose environment is already gone reports
 * that nothing was found and exits successfully.
 */
class ReleaseWorkspace extends Command
{
    protected $signature = 'factory:workspace:release {workspace : The workspace identifier}';

    protected $description = 'Stop and remove the development environment belonging to one workspace';

    public function handle(WorkspaceManager $workspaces): int
    {
        $id = (string) $this->argument('workspace');

        try {
            $release = $workspaces->release($id);
        } catch (WorkspaceException $e) {
            $this->components->error(sprintf('Could not release [%s]. %s', $id, $e->getMessage()));

            return self::FAILURE;
        }

        return $this->report($release);
    }

    private function report(EnvironmentRelease $release): int
    {
        if (! $release->removedAnything() && $release->retained === []) {
            $this->components->info(sprintf(
                'No development environment belongs to workspace [%s]; nothing was removed.',
                $release->workspaceId,
            ));

            return self::SUCCESS;
        }

        $this->components->info(sprintf('Released the environment of workspace [%s].', $release->workspaceId));

        foreach (['Containers' => $release->containers, 'Networks' => $release->networks, 'Volumes' => $release->volumes] as $label => $resources) {
            if ($resources !== []) {
                $this->components->twoColumnDetail(
                    $label.' removed',
                    implode(', ', array_map(fn (string $r) => substr($r, 0, 12), $resources)),
                );
            }
        }

        if ($release->retained !== []) {
            $this->newLine();
            $this->components->warn('Some resources were preserved for manual cleanup:');

            foreach ($release->retained as $resource) {
                $this->line('  <fg=yellow>•</> '.$resource);
            }

            $this->newLine();
            $this->components->warn(
                'Nothing was removed on the strength of its name. Remove any of the above yourself, by its exact '
                    .'identifier, once you have established that nothing else uses it.'
            );
        }

        $this->components->info(
            'The source checkout, its working branch, its local commits and every generated file are untouched, and '
                .'the workspace directory was not deleted.'
        );

        return self::SUCCESS;
    }
}
