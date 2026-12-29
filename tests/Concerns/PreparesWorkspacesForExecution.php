<?php

namespace Tests\Concerns;

use App\Workspaces\WorkspaceManager;
use Tests\Doubles\RecordingWorkspaceManager;

/**
 * A workspace root and a recording Workspace Manager, for tests of the
 * execution pipeline.
 *
 * The pipeline's job is to claim a request, ask for the right thing, and
 * record the result under the right guards. Whether Git and the Dev Container
 * CLI do what they are asked is the Workspace Manager's own question, answered
 * by its own tests, so it is stood in for here.
 */
trait PreparesWorkspacesForExecution
{
    /** Stands in for the sysadmin-provisioned workspace root. */
    private string $executionWorkspaceRoot;

    private RecordingWorkspaceManager $workspaces;

    /** Provision a root and put the recording manager in front of the real one. */
    protected function prepareExecutionWorkspaces(): RecordingWorkspaceManager
    {
        $path = sys_get_temp_dir().'/factory-execution-'.bin2hex(random_bytes(6));
        mkdir($path, 0o700, true);

        // macOS puts the system temporary directory behind a symlink, and the
        // Workspace Manager reports resolved paths.
        $this->executionWorkspaceRoot = realpath($path) ?: $path;

        config()->set('factory.workspace.root', $this->executionWorkspaceRoot);

        $this->workspaces = new RecordingWorkspaceManager;

        $this->app->instance(WorkspaceManager::class, $this->workspaces);

        return $this->workspaces;
    }

    protected function discardExecutionWorkspaces(): void
    {
        if (isset($this->executionWorkspaceRoot) && is_dir($this->executionWorkspaceRoot)) {
            exec('rm -rf '.escapeshellarg($this->executionWorkspaceRoot));
        }
    }

    /** The workspace directories that exist under the root, by identifier. */
    protected function allocatedWorkspaces(): array
    {
        return array_values(array_diff(scandir($this->executionWorkspaceRoot) ?: [], ['.', '..']));
    }
}
