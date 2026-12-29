<?php

namespace App\Workspaces;

/**
 * What one development command did inside a prepared environment.
 *
 * The distinction this object exists to preserve is that **a non-zero exit
 * code is a result, not a failure**. A test command that reports failing tests
 * has done its job; so has a linter that found problems. Infrastructure
 * failures — a missing CLI, an unreachable daemon, a container that is no
 * longer there, a command that overran its timeout — are raised as a
 * WorkspaceException instead, and never arrive here.
 *
 * Nothing is retried, and nothing interprets the exit code further.
 */
final readonly class CommandResult
{
    public function __construct(
        /**
         * The command, as the argument array it was run as.
         *
         * @var array<int, string>
         */
        public array $command,
        public int $exitCode,
        public string $output,
        public string $errorOutput,
    ) {}

    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    public function failed(): bool
    {
        return ! $this->successful();
    }
}
