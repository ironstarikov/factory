<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Helpers for tests that use the real database queue rather than Queue::fake().
 *
 * The transactional handovers are a property of the `jobs` table taking part in
 * the same transaction as `factory_requests`, so the tests that verify them
 * have to look at actual queue rows and run actual workers.
 */
trait InspectsTheDatabaseQueue
{
    /** Queue rows for one job class, in the order they were inserted. */
    protected function queuedJobs(string $class): array
    {
        return DB::table('jobs')
            ->orderBy('id')
            ->get()
            ->filter(fn ($row): bool => str_contains((string) $row->payload, str_replace('\\', '\\\\', $class)))
            ->values()
            ->all();
    }

    protected function assertQueuedOnce(string $class, ?string $queue = null): object
    {
        $rows = $this->queuedJobs($class);

        $this->assertCount(1, $rows, sprintf('Expected exactly one queued [%s].', $class));

        if ($queue !== null) {
            $this->assertSame($queue, $rows[0]->queue);
        }

        return $rows[0];
    }

    protected function assertNothingQueued(string $class): void
    {
        $this->assertCount(0, $this->queuedJobs($class), sprintf('Expected no queued [%s].', $class));
    }

    /** The job object the queue actually stored, restored from its payload. */
    protected function restoreQueuedJob(object $row): object
    {
        return unserialize(json_decode($row->payload, true)['data']['command']);
    }

    /**
     * Run real workers until the queue is empty, exactly as `queue:work` would.
     *
     * Every handover in the pipeline is exercised this way: the worker pops the
     * row the transaction committed, runs the job, and whatever that job
     * dispatches is popped on the next pass.
     *
     * Both queues are named, because execution has one of its own: a worker
     * listening only on `default` would leave the execution handover committed
     * and unconsumed, which is precisely the quiet failure the README warns
     * operators about.
     */
    protected function workTheQueue(string $queues = 'default,execution'): void
    {
        $this->artisan('queue:work', [
            '--queue' => $queues,
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--tries' => 1,
        ]);
    }
}
