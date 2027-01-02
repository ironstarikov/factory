<?php

namespace App\Workspaces;

/**
 * One workspace whose development environment has been provisioned and
 * verified.
 *
 * It exists only for an environment that came up, reported a container the
 * Dev Container CLI and Docker both agree on, and then passed every readiness
 * check. A provisioning that failed produces a WorkspaceException, never one
 * of these.
 *
 * It holds the Workspace rather than copying its fields, because the checkout
 * and the environment are separate lifecycle concerns: the checkout, its
 * working branch and its local commits survive every release, and the same
 * workspace may be provisioned again afterwards.
 *
 * What it carries is exactly what later operations need: the identity the
 * Dev Container CLI was given, so commands execute against this environment
 * and no other, and the container identity Docker confirmed, so a release can
 * prove which resources belong to this workspace. It is a plain object — there
 * is no "prepared_workspaces" table and no lifecycle state machine.
 *
 * It carries no credential. The repository PAT never reaches dev container
 * provisioning or development command execution at all, so there is nothing
 * here to leak.
 */
final readonly class PreparedWorkspace
{
    public function __construct(
        /** The source checkout this environment was provisioned from. */
        public Workspace $workspace,
        /** The development container, as Docker reports it: a full 64-character ID. */
        public string $containerId,
        /** Where the checkout is mounted inside the container, per the CLI, not per the host. */
        public string $containerWorkspaceFolder,
        /** The development user commands run as inside the container. */
        public string $remoteUser,
        /** The repository's own Dev Container definition, as an absolute host path. */
        public string $configPath,
        /**
         * The Dev Container CLI identity of this environment.
         *
         * Passed as "--id-label" to every subsequent invocation, and set as
         * labels on the container, which is what makes targeted execution and
         * targeted release possible.
         *
         * @var array<string, string>
         */
        public array $idLabels,
        /**
         * The Docker Compose project name this environment was provisioned
         * under. Only Compose-based definitions use it; it is set for every
         * environment so that two workspaces of the same repository can never
         * resolve to the same project.
         */
        public string $composeProject,
        /**
         * The readiness checks that passed, in the order they were made.
         *
         * @var array<int, string>
         */
        public array $readiness,
        /** The strategy execution using this workspace, when the caller is one; see WorkspaceOwnership. */
        public ?string $strategyExecutionId = null,
    ) {}

    /** The same workspace, used on behalf of one strategy execution. */
    public function forStrategy(string $strategyExecutionId): self
    {
        return new self(...[...get_object_vars($this), 'strategyExecutionId' => $strategyExecutionId]);
    }

    public function workspaceId(): string
    {
        return $this->workspace->id;
    }

    public function repositoryPath(): string
    {
        return $this->workspace->repositoryPath;
    }

    /** The container ID as Docker's own output abbreviates it. */
    public function shortContainerId(): string
    {
        return substr($this->containerId, 0, 12);
    }
}
