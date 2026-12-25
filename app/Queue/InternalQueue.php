<?php

namespace App\Queue;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The transactional handover between two steps of the pipeline.
 *
 * An internal handover — intake scheduling qualification, qualification
 * scheduling execution — must be impossible to half-perform: a committed
 * factory request without the job that carries it forward is work the Factory
 * has silently lost, and it recovers only by hand. So the record and the queue
 * entry are written as one database transaction.
 *
 * That only holds because Laravel's database queue is an ordinary table. The
 * requirement is therefore explicit rather than assumed:
 *
 * - the default queue connection must use the "database" driver;
 * - it must store its jobs on the same database connection as the request;
 * - it must not dispatch after commit, which would defer the insert past the
 *   transaction and reopen exactly the window this closes.
 *
 * Anything else fails here, before a single row is written, rather than
 * quietly degrading to a non-atomic handover. Dispatch goes through the bus
 * directly — a PendingDispatch would push when it is destroyed, which is
 * needlessly subtle inside a transaction, and Laravel's "after commit"
 * handling applies to either route.
 *
 * This is not a queue abstraction and not an outbox: it is one guard and one
 * DB::transaction() call. Which queue a job lands on, how it retries and how it
 * fails all remain Laravel's.
 */
final class InternalQueue
{
    /**
     * Run one handover as a single transaction on the shared connection.
     *
     * @template TReturn
     *
     * @param  string|null  $databaseConnection  Connection the record is
     *                                           stored on; null means the
     *                                           application default.
     * @param  Closure(): TReturn  $work
     * @return TReturn
     *
     * @throws UnsupportedInternalQueueException
     */
    public static function transaction(?string $databaseConnection, Closure $work): mixed
    {
        return DB::connection(self::assertTransactional($databaseConnection))->transaction($work);
    }

    /**
     * Verify that the configured queue can take part in a database
     * transaction, and return the connection both sides must share.
     *
     * @throws UnsupportedInternalQueueException
     */
    public static function assertTransactional(?string $databaseConnection): string
    {
        $name = (string) config('queue.default');
        $connection = config('queue.connections.'.$name, []);

        $driver = is_array($connection) ? ($connection['driver'] ?? null) : null;

        if ($driver !== 'database') {
            throw UnsupportedInternalQueueException::notADatabaseQueue($name, $driver);
        }

        if (filter_var($connection['after_commit'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw UnsupportedInternalQueueException::dispatchesAfterCommit($name);
        }

        $default = (string) config('database.default');
        $queueDatabase = (string) ($connection['connection'] ?? $default);
        $requestDatabase = $databaseConnection ?? $default;

        if ($queueDatabase !== $requestDatabase) {
            throw UnsupportedInternalQueueException::differentDatabaseConnection(
                $name,
                $queueDatabase,
                $requestDatabase,
            );
        }

        return $requestDatabase;
    }
}
