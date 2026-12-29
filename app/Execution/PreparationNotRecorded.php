<?php

namespace App\Execution;

use App\Workspaces\PreparedWorkspace;
use RuntimeException;

/**
 * A guarded preparation write that did not apply.
 *
 * It means something real exists — a workspace directory, a checkout, a running
 * development environment — that the request does not record, because the
 * request moved out from under this attempt. It is reported rather than
 * repaired: the alternative is deleting the only evidence that a successful
 * preparation happened, or overwriting whatever moved the request.
 *
 * It is raised by workspace preparation and by nothing else; its three named
 * constructors are the three guarded writes preparation makes.
 */
class PreparationNotRecorded extends RuntimeException
{
    public static function workspaceLocation(): self
    {
        return new self(
            'The workspace location could not be recorded against this request, so no source was acquired. The '
                .'request is no longer in the state this preparation claimed it in.'
        );
    }

    public static function acquiredSource(string $commit): self
    {
        return new self(sprintf(
            'The source was acquired at commit %s and could not be recorded against this request, so no environment '
                .'was provisioned. The workspace has been left exactly as it is for inspection.',
            $commit,
        ));
    }

    public static function preparedEnvironment(PreparedWorkspace $prepared): self
    {
        return new self(sprintf(
            'A development environment was prepared in workspace %s, container %s, and could not be recorded against '
                .'this request. It has deliberately not been released: it is the only evidence that preparation '
                .'succeeded.',
            $prepared->workspaceId(),
            $prepared->shortContainerId(),
        ));
    }
}
