<?php

namespace App\Execution;

use App\Enums\FactoryRequestStatus;
use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeException;
use App\OpenCode\WorkspaceLock;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Closure;

/**
 * A running strategy owns its workspace, between its invocations as well as
 * during them.
 *
 * There is no ownership record. A request that is `executing` is the record,
 * whether or not a process is still behind it, and ownership ends when an
 * outcome is recorded.
 *
 * Checking it and then acting is a race with the claim, so both sides hold a
 * lock the claim needs as well: the workspace's own for anything that works in
 * the container, and the one here for releasing it. Releasing does not take
 * the former, because a hung installation must not stand in its way.
 */
final class WorkspaceOwnership
{
    /**
     * Refuse work in a workspace another execution owns. Call it while holding the workspace's lock.
     *
     * @throws OpenCodeException
     */
    public static function refuse(PreparedWorkspace $prepared): void
    {
        $owner = FactoryRequest::executingIn($prepared->workspaceId());

        // An owner with no recorded identity is still somebody, and nobody is not it.
        if ($owner !== null && ($prepared->strategyExecutionId === null
            || $owner->strategy_execution_id !== $prepared->strategyExecutionId)) {
            throw OpenCodeException::workspaceOwnedByStrategy($prepared->workspaceId(), $owner->id);
        }
    }

    /**
     * Do something destructive to a workspace, unless a strategy owns it or is about to.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws WorkspaceException
     */
    public static function whenReleased(string $workspaceId, Closure $callback): mixed
    {
        $status = fn (): ?FactoryRequestStatus => FactoryRequest::query()->where('workspace_id', $workspaceId)->first()?->status;
        $refuse = function () use ($status, $workspaceId): void {
            if ($status() === FactoryRequestStatus::Executing) {
                throw WorkspaceException::ownedByStrategy($workspaceId);
            }
        };

        $refuse();

        // Only a prepared workspace can still be claimed.
        if ($status() !== FactoryRequestStatus::Prepared || ! is_dir(Workspace::pathFor($workspaceId))) {
            return $callback();
        }

        try {
            return WorkspaceLock::hold(
                self::lockDirectory(Workspace::pathFor($workspaceId)),
                fn () => WorkspaceException::ownedByStrategy($workspaceId),
                function () use ($refuse, $callback): mixed {
                    $refuse();

                    return $callback();
                },
            );
        } catch (OpenCodeException $e) {
            throw WorkspaceException::ownershipNotEstablished($e->getMessage());
        }
    }

    /**
     * Hold everything that could be changing a workspace still while it is claimed.
     *
     * @template T
     *
     * @param  Closure(): StrategyExecutionRefused  $busy
     * @param  Closure(): T  $claim
     * @return T
     *
     * @throws StrategyExecutionRefused
     * @throws OpenCodeException When a lock could not be created.
     */
    public static function claiming(PreparedWorkspace $prepared, string $workspaceLock, Closure $busy, Closure $claim): mixed
    {
        return WorkspaceLock::hold(
            self::lockDirectory($prepared->workspace->path),
            $busy,
            fn (): mixed => WorkspaceLock::hold($workspaceLock, $busy, $claim),
        );
    }

    private static function lockDirectory(string $workspacePath): string
    {
        return $workspacePath.DIRECTORY_SEPARATOR.'ownership';
    }
}
