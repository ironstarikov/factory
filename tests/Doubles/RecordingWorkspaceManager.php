<?php

namespace Tests\Doubles;

use App\Models\Repository;
use App\Workspaces\CommandResult;
use App\Workspaces\DevContainers;
use App\Workspaces\EnvironmentRelease;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use App\Workspaces\WorkspaceManager;
use Closure;

/**
 * A Workspace Manager that records what execution asked of it.
 *
 * Workspace preparation is a conversation with Git, GitHub and Docker, and the
 * Workspace Manager's own tests already hold it to account for every part of
 * it — against a real repository, a real checkout and a faked Dev Container
 * CLI. The execution pipeline's tests are about something else entirely: which
 * repository and which reference were asked for, with which reserved
 * identifier, in which order relative to the guarded writes, and what the
 * request records afterwards.
 *
 * So this stands in for the real thing and answers the way it does. It
 * allocates a genuine workspace directory under the configured root, because
 * the persisted path has to point at something; everything beyond that is
 * recorded rather than performed, and either half can be made to fail with the
 * real WorkspaceException the real thing would have raised.
 *
 * It deliberately does not reimplement any of the Workspace Manager's
 * safeguards. A test that cares whether a reference is resolved correctly, a
 * credential stays out of a URL, or a container is confirmed with Docker
 * belongs in that class's own tests.
 */
class RecordingWorkspaceManager extends WorkspaceManager
{
    /** Every checkout asked for: the repository, the reference and the reserved ID. */
    public array $checkouts = [];

    /** The workspace IDs provisioning was asked for, in order. */
    public array $provisioned = [];

    /** Commands execution asked to run inside a prepared environment. */
    public array $executed = [];

    /** Workspace IDs release was asked for. */
    public array $released = [];

    /** Raised instead of acquiring source, when set. */
    public ?WorkspaceException $checkoutFailure = null;

    /** Raised instead of provisioning, when set. */
    public ?WorkspaceException $provisionFailure = null;

    /** Puts real source in the checkout and answers its commit, for work that looks at it. @var (Closure(string, string): string)|null */
    public ?Closure $source = null;

    /** Run after a successful checkout, before it returns: a window for a race. */
    public ?Closure $afterCheckout = null;

    /** Run after a successful provisioning, before it returns. */
    public ?Closure $afterProvision = null;

    /** The container the next provisioning reports. */
    public string $containerId = 'aa11bb22cc33dd44ee55ff6677889900aa11bb22cc33dd44ee55ff6677889900';

    /** Where the last failed provisioning retained its diagnostics. */
    public ?string $diagnostics = null;

    /** The constructor's dependencies are not used: nothing here runs a subprocess. */
    public function __construct() {}

    public function checkout(Repository $repository, ?string $reference = null, ?string $workspaceId = null): Workspace
    {
        $this->checkouts[] = [
            'repository_id' => $repository->id,
            'reference' => $reference,
            'workspace_id' => $workspaceId,
        ];

        if ($this->checkoutFailure !== null) {
            throw $this->checkoutFailure;
        }

        $id = $workspaceId ?? '01JF8Z4K3M7Q0X9V2T6B5N1C4D';
        $path = Workspace::pathFor($id);
        $repositoryPath = Workspace::repositoryPathFor($path);

        // A real directory, 0700, exactly where the real thing would put one:
        // the persisted workspace path has to point at something, and a test
        // that releases or inspects a workspace needs it to be there.
        is_dir($repositoryPath) || mkdir($repositoryPath, 0o700, true);

        $workspace = new Workspace(
            id: $id,
            repositoryId: $repository->id,
            path: $path,
            repositoryPath: $repositoryPath,
            reference: (string) ($reference ?? $repository->default_branch),
            commit: $this->source === null
                ? $this->commitFor($id)
                : ($this->source)($repositoryPath, Workspace::branchName($id)),
            branch: Workspace::branchName($id),
        );

        if ($this->afterCheckout !== null) {
            ($this->afterCheckout)($workspace);
        }

        return $workspace;
    }

    public function provision(Workspace $workspace): PreparedWorkspace
    {
        $this->provisioned[] = $workspace->id;

        if ($this->provisionFailure !== null) {
            throw $this->provisionFailure;
        }

        $prepared = new PreparedWorkspace(
            workspace: $workspace,
            containerId: $this->containerId,
            containerWorkspaceFolder: '/workspaces/repository',
            remoteUser: 'vscode',
            configPath: $workspace->repositoryPath.'/.devcontainer/devcontainer.json',
            idLabels: [
                DevContainers::WORKSPACE_LABEL => $workspace->id,
                DevContainers::FOLDER_LABEL => $workspace->repositoryPath,
            ],
            composeProject: DevContainers::composeProject($workspace->id),
            readiness: [
                'the development container is running',
                'commands execute inside it',
            ],
        );

        if ($this->afterProvision !== null) {
            ($this->afterProvision)($prepared);
        }

        return $prepared;
    }

    public function execute(PreparedWorkspace $prepared, array $command, ?int $timeout = null): CommandResult
    {
        $this->executed[] = $command;

        return new CommandResult(command: $command, exitCode: 0, output: '', errorOutput: '');
    }

    public function release(PreparedWorkspace|Workspace|string $workspace): EnvironmentRelease
    {
        $id = match (true) {
            $workspace instanceof PreparedWorkspace => $workspace->workspaceId(),
            $workspace instanceof Workspace => $workspace->id,
            default => $workspace,
        };

        $this->released[] = $id;

        return new EnvironmentRelease(
            workspaceId: $id,
            containers: [$this->containerId],
            networks: [],
            volumes: [],
            retained: [],
        );
    }

    public function diagnosticsPath(): ?string
    {
        return $this->diagnostics;
    }

    /** A plausible full object name, derived from the workspace so it is stable. */
    private function commitFor(string $workspaceId): string
    {
        return substr(hash('sha1', $workspaceId), 0, 40);
    }
}
