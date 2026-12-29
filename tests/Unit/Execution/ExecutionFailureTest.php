<?php

namespace Tests\Unit\Execution;

use App\Execution\ExecutionFailure;
use App\Execution\PreparationNotRecorded;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How a preparation failure is classified, and what of it may be served.
 *
 * The classification exists so that an operator can tell a clone that failed
 * from a credential GitHub rejected, and a build that failed from an
 * environment that came up unusable — without reading a sentence meant for a
 * human. The sanitisation exists because the same record is served to the
 * caller that submitted the request.
 */
class ExecutionFailureTest extends TestCase
{
    public function test_it_takes_the_workspace_managers_own_phase_and_type(): void
    {
        $failure = ExecutionFailure::fromWorkspace(
            WorkspaceException::readinessCheckFailed('git is not installed')->during('readiness'),
            ExecutionFailure::WORKSPACE_ALLOCATION,
        );

        $this->assertSame('readiness', $failure->phase);
        $this->assertSame('readiness_check_failed', $failure->type);
        $this->assertStringContainsString('git is not installed', $failure->message);
    }

    /**
     * The Workspace Manager labels the stages it has entered. A failure raised
     * before the first of them is either reference validation or workspace
     * allocation, and those are told apart by type.
     */
    public function test_an_unphased_failure_falls_back_by_type(): void
    {
        $reference = ExecutionFailure::fromWorkspace(
            WorkspaceException::invalidReference('..'),
            ExecutionFailure::WORKSPACE_ALLOCATION,
        );

        $allocation = ExecutionFailure::fromWorkspace(
            WorkspaceException::allocationFailed('/srv/workspaces/01J'),
            ExecutionFailure::WORKSPACE_ALLOCATION,
        );

        $this->assertSame('reference-resolution', $reference->phase);
        $this->assertSame('workspace-allocation', $allocation->phase);
    }

    public function test_a_message_that_names_a_host_path_is_substituted(): void
    {
        $failure = ExecutionFailure::fromWorkspace(
            WorkspaceException::workspaceRootNotWritable('/srv/factory/workspaces'),
            ExecutionFailure::WORKSPACE_ALLOCATION,
        );

        $this->assertStringNotContainsString('/srv/factory', $failure->message);
        $this->assertSame('workspace_root_not_writable', $failure->type);
    }

    public function test_it_keeps_the_container_and_diagnostics_for_an_operator(): void
    {
        $failure = ExecutionFailure::fromWorkspace(
            WorkspaceException::buildFailed()
                ->during('environment')
                ->withContainer(str_repeat('a', 64))
                ->withDiagnostics('/srv/workspaces/01J/diagnostics/provision.log'),
            ExecutionFailure::WORKSPACE_ALLOCATION,
        );

        $this->assertSame(str_repeat('a', 64), $failure->containerId);
        $this->assertSame('/srv/workspaces/01J/diagnostics/provision.log', $failure->diagnosticsPath);

        // Both are in the record, and neither is in what is served.
        $recorded = $failure->toArray('2026-12-29T09:00:00+00:00');

        $this->assertSame(str_repeat('a', 64), $recorded['container_id']);
        $this->assertSame(
            ['phase', 'type', 'message', 'failed_at'],
            array_keys((array) ExecutionFailure::sanitised($recorded)),
        );
    }

    public function test_a_timeout_is_its_own_finding(): void
    {
        foreach ([new TimeoutExceededException('out of time'), new MaxAttemptsExceededException('exhausted')] as $e) {
            $failure = ExecutionFailure::fromThrowable($e);

            $this->assertSame(ExecutionFailure::TIMEOUT, $failure->phase);
            $this->assertSame('execution_timeout', $failure->type);
        }
    }

    public function test_a_guarded_write_that_did_not_apply_is_a_persistence_failure(): void
    {
        $failure = ExecutionFailure::fromThrowable(PreparationNotRecorded::preparedEnvironment(
            new PreparedWorkspace(
                workspace: new Workspace(
                    id: '01JF8Z4K3M7Q0X9V2T6B5N1C4D',
                    repositoryId: '01MAZS6N2DV7AYRV7DTE7RMKFW',
                    path: '/srv/workspaces/01JF8Z4K3M7Q0X9V2T6B5N1C4D',
                    repositoryPath: '/srv/workspaces/01JF8Z4K3M7Q0X9V2T6B5N1C4D/repository',
                    reference: 'main',
                    commit: str_repeat('a1b2', 10),
                    branch: 'factory/01JF8Z4K3M7Q0X9V2T6B5N1C4D',
                ),
                containerId: str_repeat('c', 64),
                containerWorkspaceFolder: '/workspaces/repository',
                remoteUser: 'vscode',
                configPath: '/srv/workspaces/01J/repository/.devcontainer/devcontainer.json',
                idLabels: [],
                composeProject: 'factory-01jf8z4k3m7q0x9v2t6b5n1c4d',
                readiness: [],
            ),
        ));

        $this->assertSame(ExecutionFailure::PERSISTENCE, $failure->phase);
        $this->assertSame('not_recorded', $failure->type);
        $this->assertStringContainsString('deliberately not been released', $failure->message);
    }

    /**
     * An exception from anywhere else has a message nothing establishes the
     * provenance of, so only its class name is kept — the same rule
     * qualification applies to a provider exception.
     */
    public function test_an_unclassified_failure_never_forwards_its_message(): void
    {
        $failure = ExecutionFailure::fromThrowable(new RuntimeException('Bearer sk-secret-token leaked in here'));

        $this->assertStringNotContainsString('sk-secret-token', $failure->message);
        $this->assertSame('RuntimeException', $failure->type);
    }

    public function test_sanitising_nothing_is_nothing(): void
    {
        $this->assertNull(ExecutionFailure::sanitised(null));
    }
}
