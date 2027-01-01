<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;

/**
 * Where a workspace's execution hold lives, and who has to read it.
 *
 * One small JSON record beside the server ownership record, in the workspace's
 * own `opencode/` directory, written by whatever could not establish that the
 * container was safe to work in again — an interruption, a failed start, or a
 * publishing invocation that could not account for its credential — and removed by the only thing entitled to remove one, which is an
 * administrator saying so out loud.
 *
 * It is a file rather than a database row deliberately, and for the same
 * reason the server ownership record is: it has to be readable by whatever
 * process next touches this workspace, including one started after the
 * Factory was restarted, and it has to live next to the thing it describes. A
 * hold also has to survive a Factory that cannot reach its own database, which
 * is exactly the situation a half-stopped container tends to accompany.
 *
 * ## Refusing is the whole interface
 *
 * `refuse()` is called by every entry point into engineering execution — the
 * server lifecycle before it starts anything, and the engineering invocation
 * before it submits anything. An unreadable record refuses too: a hold that
 * could not be parsed is not a hold that was not placed, and the only safe
 * reading of a corrupt one is the one that stops work.
 *
 * Nothing here removes a container, releases a workspace, kills a process or
 * expires a hold on a timer.
 */
class ExecutionHolds
{
    /** The directory, inside the workspace, the OpenCode records live in. */
    private const DIRECTORY = 'opencode';

    /** The record itself. */
    private const RECORD = 'execution-hold.json';

    /** Where one workspace's hold record lives. */
    public function recordPath(PreparedWorkspace $prepared): string
    {
        return $prepared->workspace->path.DIRECTORY_SEPARATOR.self::DIRECTORY.DIRECTORY_SEPARATOR.self::RECORD;
    }

    /**
     * The hold this workspace is under, or null when it is under none.
     *
     * @throws OpenCodeException An unreadable record, which is itself a refusal.
     */
    public function current(PreparedWorkspace $prepared): ?ExecutionHold
    {
        $path = $this->recordPath($prepared);

        if (! is_file($path)) {
            return null;
        }

        $record = json_decode((string) @file_get_contents($path), true);

        if (! is_array($record)) {
            throw OpenCodeException::holdRecordNotReadable(sprintf('[%s] is not readable as JSON', $path));
        }

        return ExecutionHold::fromArray($record, $prepared->workspaceId());
    }

    /**
     * Refuse any engineering execution in a held workspace.
     *
     * @throws OpenCodeException
     */
    public function refuse(PreparedWorkspace $prepared): void
    {
        $hold = $this->current($prepared);

        if ($hold !== null) {
            throw OpenCodeException::executionHeld($prepared->workspaceId(), $hold->refusal());
        }
    }

    /** Whether this workspace is held, without raising about it. */
    public function held(PreparedWorkspace $prepared): bool
    {
        try {
            return $this->current($prepared) !== null;
        } catch (OpenCodeException) {
            // An unreadable record is a hold. It is reported as one everywhere
            // a refusal is made; this answer exists for reporting, and the
            // cautious reading is the only one available.
            return true;
        }
    }

    /**
     * Place a hold, or leave an existing one exactly as it is.
     *
     * An existing hold is never overwritten. The first one recorded what the
     * Factory knew when the container's state first became uncertain, and a
     * second interruption's account of the same container is a worse record
     * than the first: by then a server has been terminated, sessions have been
     * interrupted and the evidence has moved.
     *
     * @throws OpenCodeException
     */
    public function place(PreparedWorkspace $prepared, ExecutionHold $hold): ExecutionHold
    {
        $existing = $this->currentOrNull($prepared);

        if ($existing !== null) {
            return $existing;
        }

        return $this->write($prepared, $hold);
    }

    /**
     * Place a hold, or add its reason to the one that is already there.
     *
     * For a second reason that is not another account of the first. The
     * existing record keeps everything it said, and whoever releases it is
     * told both. One that cannot be read is left alone: it still refuses.
     *
     * @throws OpenCodeException
     */
    public function placeOrAnnotate(PreparedWorkspace $prepared, ExecutionHold $hold): ExecutionHold
    {
        try {
            $existing = $this->current($prepared);
        } catch (OpenCodeException) {
            return $this->place($prepared, $hold);
        }

        return $this->write($prepared, $existing?->withNote($hold->refusal()) ?? $hold);
    }

    /** @throws OpenCodeException */
    private function write(PreparedWorkspace $prepared, ExecutionHold $hold): ExecutionHold
    {
        $path = $this->recordPath($prepared);
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::holdRecordNotWritable(sprintf('[%s] could not be created', $directory));
        }

        $staged = $path.'.incoming';
        $contents = (string) json_encode($hold->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($staged, $contents) === false || ! @rename($staged, $path)) {
            @unlink($staged);

            throw OpenCodeException::holdRecordNotWritable(sprintf('[%s] could not be written', $path));
        }

        @chmod($path, 0o600);

        return $hold;
    }

    /**
     * Release a hold, because an administrator has established what was
     * running and dealt with it.
     *
     * The only way out. Nothing calls this except the administrative command,
     * and the command takes no part in deciding whether it should be called.
     *
     * @throws OpenCodeException
     */
    public function release(PreparedWorkspace $prepared): ExecutionHold
    {
        $hold = $this->currentOrNull($prepared);

        if ($hold === null) {
            throw OpenCodeException::noExecutionHold($prepared->workspaceId());
        }

        $path = $this->recordPath($prepared);

        if (is_file($path) && ! @unlink($path)) {
            throw OpenCodeException::holdRecordNotWritable(sprintf('[%s] could not be removed', $path));
        }

        return $hold;
    }

    /**
     * The hold, treating an unreadable record as a hold with no detail.
     *
     * Used where the alternative to a bad record is no record at all —
     * placing one, and releasing one — because refusing to overwrite or
     * remove a corrupt hold would leave a workspace permanently stuck with no
     * administrative way out.
     */
    private function currentOrNull(PreparedWorkspace $prepared): ?ExecutionHold
    {
        try {
            return $this->current($prepared);
        } catch (OpenCodeException) {
            return new ExecutionHold(
                workspaceId: $prepared->workspaceId(),
                containerId: $prepared->containerId,
                reason: 'a hold record is present on this workspace and could not be read',
                state: InterruptionOutcome::UNCERTAIN,
            );
        }
    }
}
