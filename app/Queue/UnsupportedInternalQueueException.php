<?php

namespace App\Queue;

use RuntimeException;

/**
 * The configured queue cannot carry an internal pipeline handover.
 *
 * Raised before any work is written, so an incompatible configuration fails
 * loudly and leaves nothing half-committed behind it.
 */
class UnsupportedInternalQueueException extends RuntimeException
{
    public static function notADatabaseQueue(string $connection, ?string $driver): self
    {
        return new self(sprintf(
            'Internal pipeline handovers require the [database] queue driver, but queue connection [%s] uses [%s]. '
            .'A handover must be inserted inside the same database transaction as the request it belongs to.',
            $connection,
            $driver ?? 'none',
        ));
    }

    public static function dispatchesAfterCommit(string $connection): self
    {
        return new self(sprintf(
            'Queue connection [%s] is configured to dispatch after commit, which defers the handover until after the '
            .'transaction has committed and reopens the interruption window atomic insertion exists to close. '
            .'Set its "after_commit" option to false.',
            $connection,
        ));
    }

    public static function differentDatabaseConnection(
        string $queueConnection,
        string $queueDatabase,
        string $requestDatabase,
    ): self {
        return new self(sprintf(
            'Queue connection [%s] stores its jobs on database connection [%s], but factory requests are stored on '
            .'[%s]. Two connections cannot share one transaction, so the handover could not be made atomic.',
            $queueConnection,
            $queueDatabase,
            $requestDatabase,
        ));
    }
}
