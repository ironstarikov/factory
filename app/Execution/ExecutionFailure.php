<?php

namespace App\Execution;

use App\Workspaces\WorkspaceException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Why one factory request's workspace preparation did not complete.
 *
 * Recorded under `execution_failure`, which is deliberately a different column
 * from `qualification_result`: the Factory accepting a request and the Factory
 * failing to acquire an environment for it are separate facts, and an
 * operational failure must never be read as the Factory changing its mind
 * about the work. The accepted decision and the selected strategy are left
 * exactly as qualification wrote them.
 *
 * Four fields are the contract — the phase preparation reached, a stable
 * machine-readable type, a sentence, and when it happened — and two more are
 * kept for an administrator: the development container, when one got as far as
 * existing, and where the Workspace Manager retained the subprocess output
 * behind the failure.
 *
 * Nothing here quotes a credential, a raw authentication result or unrestricted
 * subprocess output. The Workspace Manager already classifies failures by *how*
 * a command failed rather than by what it printed, and this inherits that: the
 * sentence is one the application wrote itself. The one group of its messages
 * that names a path on the Factory host is substituted rather than forwarded,
 * because {@see self::sanitised()} serves this record to API callers.
 */
final readonly class ExecutionFailure
{
    /** The persisted repository association is not one the Factory may work on. */
    public const REPOSITORY_AVAILABILITY = 'repository-availability';

    /** A private workspace directory could not be claimed under the configured root. */
    public const WORKSPACE_ALLOCATION = 'workspace-allocation';

    /** The repository's identity or its credential could not be established with GitHub. */
    public const REPOSITORY_ACCESS = 'repository-access';

    /** The persisted effective reference is not one the Factory will look up, or does not exist. */
    public const REFERENCE_RESOLUTION = 'reference-resolution';

    /**
     * Cloning, resolving and branching the source.
     *
     * This and the three phases above and below it are the Workspace Manager's
     * own stage labels, restated here because they are part of what the status
     * endpoint serves. They are not redefined: whatever the exception says it
     * was doing wins.
     */
    public const SOURCE_ACQUISITION = 'source-acquisition';

    /** Reading the repository's Dev Container definition, and provisioning from it. */
    public const ENVIRONMENT = 'environment';

    /** The environment came up but could not be worked in. */
    public const READINESS = 'readiness';

    /** Preparation succeeded, or progressed, and the guarded write recording it did not. */
    public const PERSISTENCE = 'persistence';

    /** The whole preparation exceeded the execution job's wall-clock limit. */
    public const TIMEOUT = 'execution-timeout';

    /**
     * Failures the Workspace Manager raises before it has declared a phase.
     *
     * It labels the stages it has entered — repository access, source
     * acquisition, environment, readiness — and everything before the first of
     * those is unlabelled: validating the reference it is about to look up, and
     * claiming the workspace directory. There are only two answers, so this is
     * a two-entry exception list rather than a table of all fifty-odd failures.
     */
    private const UNPHASED = [
        'invalid_reference' => self::REFERENCE_RESOLUTION,
    ];

    public function __construct(
        public string $phase,
        public string $type,
        public string $message,
        public ?string $containerId = null,
        public ?string $diagnosticsPath = null,
    ) {}

    /**
     * The repository availability preflight refused this request.
     *
     * The type is the same stable reason intake reports to a caller that names
     * an unavailable repository, because it is the same question asked again at
     * a later moment.
     */
    public static function repositoryUnavailable(string $type, string $message): self
    {
        return new self(self::REPOSITORY_AVAILABILITY, $type, $message);
    }

    /**
     * One Workspace Manager failure, as this request will record it.
     *
     * @param  string  $phase  The fallback for an unphased failure; the
     *                         exception's own label, and then {@see self::UNPHASED},
     *                         both win over it.
     */
    public static function fromWorkspace(WorkspaceException $exception, string $phase): self
    {
        $type = (string) ($exception->type ?? 'workspace_failure');

        return new self(
            phase: $exception->phase ?? self::UNPHASED[$type] ?? $phase,
            type: $type,
            message: $exception->namesHostPath
                // Its sentence names a directory on the Factory host, so it is
                // not the sentence a caller is given. The full explanation
                // reaches the log and the failed-jobs table.
                ? 'The workspace could not be prepared under the configured workspace root.'
                : $exception->getMessage(),
            containerId: $exception->containerId,
            diagnosticsPath: $exception->diagnosticsPath,
        );
    }

    /**
     * Whatever the queue gave up on, when nothing closer to the failure
     * recorded one first.
     *
     * Reached from the job's failure callback. A timeout is the case worth
     * naming: preparation is a long operation with external side effects, and
     * "the attempt ran out of time" is a different operational finding from
     * "an operation failed".
     */
    public static function fromThrowable(?Throwable $exception): self
    {
        if ($exception instanceof WorkspaceException) {
            return self::fromWorkspace($exception, self::ENVIRONMENT);
        }

        if ($exception instanceof PreparationNotRecorded) {
            // Its message is written here too, and names a workspace, a commit
            // or a container — never a host path.
            return new self(self::PERSISTENCE, 'not_recorded', $exception->getMessage());
        }

        $timedOut = $exception instanceof TimeoutExceededException
            || $exception instanceof MaxAttemptsExceededException;

        if ($timedOut) {
            return new self(
                self::TIMEOUT,
                'execution_timeout',
                'Workspace preparation did not finish within the execution job timeout. Nothing was retried, and '
                    .'whatever it had created was left in place for inspection.',
            );
        }

        return new self(
            self::ENVIRONMENT,
            $exception === null ? 'unknown' : class_basename($exception),
            // The exception's own message is not forwarded: unlike a
            // WorkspaceException, nothing establishes that this one was
            // written by this application.
            sprintf(
                'Workspace preparation stopped with a [%s].',
                $exception === null ? 'unknown failure' : class_basename($exception),
            ),
        );
    }

    /**
     * The record as it is persisted.
     *
     * @return array<string, mixed>
     */
    public function toArray(string $failedAt): array
    {
        return [
            'phase' => $this->phase,
            'type' => $this->type,
            'message' => $this->message,
            'failed_at' => $failedAt,

            // Administrative, and withheld from the API: a container identity
            // is of no use to a caller, and the diagnostics path is a path on
            // the Factory host.
            'container_id' => $this->containerId,
            'diagnostics_path' => $this->diagnosticsPath,
        ];
    }

    /**
     * The part of a recorded failure that may be served to a caller.
     *
     * A whitelist, not a blacklist: a field added to the record for an
     * operator does not become public by being added.
     *
     * @param  array<string, mixed>|null  $failure
     * @return array<string, mixed>|null
     */
    public static function sanitised(?array $failure): ?array
    {
        if ($failure === null) {
            return null;
        }

        return [
            'phase' => $failure['phase'] ?? null,
            'type' => $failure['type'] ?? null,
            'message' => $failure['message'] ?? null,
            'failed_at' => $failure['failed_at'] ?? null,
        ];
    }
}
