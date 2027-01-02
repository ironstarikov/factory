<?php

namespace App\OpenCode;

use Closure;
use Throwable;

/**
 * One workspace's local coordination lock.
 *
 * An exclusive advisory lock on one file beside the workspace, which is the
 * simplest mechanism that cannot be got wrong: installing a runtime and
 * configuring one are different operations on the same workspace, and they
 * must not interleave with each other or with themselves. There is no
 * distributed lock, no Redis, no database row and no scheduled reconciliation
 * — a workspace is worked on by one process on one host.
 *
 * Non-blocking on purpose. Waiting behind another process that is copying a
 * 268 MB executable is not better than saying so.
 */
final class WorkspaceLock
{
    /**
     * Run one callback while holding the lock for one workspace.
     *
     * @template T
     *
     * @param  string  $directory  The Factory's own metadata directory beside the workspace.
     * @param  Closure(): Throwable  $busy  The failure to raise when another process holds it.
     * @param  Closure(): T  $callback
     * @return T
     *
     * @throws OpenCodeException
     */
    public static function hold(string $directory, Closure $busy, Closure $callback): mixed
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::manifestNotWritable(sprintf('[%s] could not be created', $directory));
        }

        $handle = @fopen($directory.DIRECTORY_SEPARATOR.'.lock', 'c');

        if ($handle === false) {
            throw OpenCodeException::manifestNotWritable(sprintf('a lock file could not be created in [%s]', $directory));
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw $busy();
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
