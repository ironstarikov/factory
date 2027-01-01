<?php

namespace App\OpenCode;

/**
 * The Factory's durable claim on one OpenCode server process.
 *
 * It is the answer to a question that only looks simple: *which* process, in
 * *which* container, is this workspace's server? "The one on port 4731" is not
 * an answer — a port is a rendezvous, not an identity. "PID 1454" is not an
 * answer either, because PIDs are reused, and the window in which a lifecycle
 * is most likely to be interrupted is exactly the window in which a PID is
 * most likely to be recycled by the churn of an engineering container.
 *
 * So identity here is four things together:
 *
 * - The **container**, as Docker reports it, re-confirmed before anything is
 *   signalled.
 * - The **kernel boot** the process id belongs to. "/proc/<pid>/stat" measures
 *   a process's start time in clock ticks since boot, which is a stable
 *   identity within one boot and meaningless across two.
 * - The **process id** and its **start time in ticks**. Together these are
 *   unforgeable by accident: a recycled PID has a later start time, so a
 *   mismatch is positive evidence that the original process is gone rather
 *   than an absence of evidence that it is there.
 * - A **launch marker**, a random non-secret token delivered to the process in
 *   its environment. It is what makes an interrupted lifecycle recoverable:
 *   if the Factory is killed between launching a server and writing down its
 *   PID, the marker still identifies that process, and nothing else in the
 *   container carries it.
 *
 * What is deliberately *not* here is as important. There is no password, no
 * provider credential, no configuration document and no environment dump. The
 * record is written to the Factory's own metadata directory beside the
 * checkout — never inside the repository — and it is read by operators and by
 * failure reports, so everything in it is safe to print.
 *
 * It is one small JSON file. There is no server table, no process registry, no
 * heartbeat, no scheduled scanner and no state machine beyond the two states
 * below, because a workspace is worked on by one process on one host and the
 * only durable fact worth keeping is which process to signal.
 */
final readonly class ServerOwnership
{
    /**
     * A server has been launched and its process identity is not yet recorded.
     *
     * Written *before* the launch, so that an interruption at the worst
     * possible moment — after the process exists and before anything knows its
     * PID — still leaves behind the container, the port and the marker, which
     * is enough to find it, identify it and stop it.
     */
    public const STARTING = 'starting';

    /** A server has been launched and its process identity is recorded. */
    public const RUNNING = 'running';

    /** "Operation not permitted" — the process exists and is not ours to signal. */
    private const EPERM = 1;

    public function __construct(
        public string $workspaceId,
        public string $containerId,
        /** The development user the server runs as. */
        public string $developmentUser,
        /** STARTING or RUNNING. */
        public string $state,
        /** The pinned executable inside the container. */
        public string $executable,
        /** The repository checkout inside the container; the server's working directory. */
        public string $directory,
        /** The loopback interface it was bound to, inside the container. */
        public string $hostname,
        public int $port,
        /** The random non-secret launch marker delivered in the process environment. */
        public string $marker,
        /** When the launch was recorded, as an ISO-8601 string. */
        public string $startedAt,
        /** The Factory host process that owns this server. @var array{host: string, pid: int, started_at: string} */
        public array $owner,
        /** The container's kernel boot identity; null until the launch reported it. */
        public ?string $bootId = null,
        /** The server's process id inside the container; null while STARTING. */
        public ?int $pid = null,
        /** Its start time in clock ticks since boot; null while STARTING. */
        public ?string $startTicks = null,
        /** The OpenCode version the workspace is pinned to. */
        public ?string $version = null,
        /** The digest of the configuration installed when it was started. */
        public ?string $configurationDigest = null,
        /**
         * The path inside the container that whoever gets there first creates:
         * the launch, in order to proceed, or the Factory, in order to make
         * sure it never does. Null on a record written before launches had one.
         */
        public ?string $launchClaim = null,
    ) {}

    public function isStarting(): bool
    {
        return $this->state === self::STARTING;
    }

    public function isRunning(): bool
    {
        return $this->state === self::RUNNING;
    }

    /** Whether this record identifies a specific process rather than only a launch. */
    public function identifiesProcess(): bool
    {
        return $this->pid !== null && $this->startTicks !== null;
    }

    /**
     * Whether the Factory process that started this server is still alive.
     *
     * Only answerable on the host that started it, and only as far as a PID
     * goes — the owning PID may itself have been reused. It is therefore
     * reported, never acted on: every refusal in the lifecycle is driven by
     * the record's existence, not by this. Null means "not answerable from
     * here", which is a different thing from "no".
     */
    public function ownerAlive(): ?bool
    {
        if ($this->owner['host'] !== (string) gethostname()) {
            return null;
        }

        if (! function_exists('posix_kill') || $this->owner['pid'] <= 0) {
            return null;
        }

        if (posix_kill($this->owner['pid'], 0)) {
            return true;
        }

        // EPERM: the process is there and belongs to somebody else, which is a
        // live process and a recycled PID at the same time. Either way it is
        // not evidence that the owner is gone.
        return posix_get_last_error() === self::EPERM;
    }

    /** The record kept beside the workspace. */
    public function toArray(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => $this->containerId,
            'development_user' => $this->developmentUser,
            'state' => $this->state,
            'executable' => $this->executable,
            'directory' => $this->directory,
            'hostname' => $this->hostname,
            'port' => $this->port,
            'marker' => $this->marker,
            'started_at' => $this->startedAt,
            'owner' => $this->owner,
            'boot_id' => $this->bootId,
            'pid' => $this->pid,
            'start_ticks' => $this->startTicks,
            'version' => $this->version,
            'configuration_sha256' => $this->configurationDigest,
            'launch_claim' => $this->launchClaim,
        ];
    }

    /**
     * The same record, now naming the process that was actually launched.
     *
     * This is the second of the two writes a start performs, and the only
     * transition the record has.
     */
    public function asRunning(string $bootId, int $pid, string $startTicks): self
    {
        return new self(
            workspaceId: $this->workspaceId,
            containerId: $this->containerId,
            developmentUser: $this->developmentUser,
            state: self::RUNNING,
            executable: $this->executable,
            directory: $this->directory,
            hostname: $this->hostname,
            port: $this->port,
            marker: $this->marker,
            startedAt: $this->startedAt,
            owner: $this->owner,
            bootId: $bootId,
            pid: $pid,
            startTicks: $startTicks,
            version: $this->version,
            configurationDigest: $this->configurationDigest,
            launchClaim: $this->launchClaim,
        );
    }

    /**
     * Read one record back, or fail saying why it could not be trusted.
     *
     * Validation is deliberately unforgiving. A record that does not describe
     * a specific container, a specific port and a specific marker cannot be
     * used to identify a process, and a record that cannot identify a process
     * is not a weaker claim than one that can — it is a reason to stop,
     * because the thing it half-describes may well be running.
     *
     * @param  array<string, mixed>  $record
     *
     * @throws OpenCodeException
     */
    public static function fromArray(array $record, string $workspaceId): self
    {
        $fail = static fn (string $because): OpenCodeException => OpenCodeException::serverRecordNotReadable($because);

        if ((string) ($record['workspace_id'] ?? '') !== $workspaceId) {
            throw $fail('it names a different workspace');
        }

        $state = (string) ($record['state'] ?? '');

        if (! in_array($state, [self::STARTING, self::RUNNING], true)) {
            throw $fail('it does not say whether the server was launched or recorded');
        }

        if (preg_match('/^[0-9a-f]{64}$/', (string) ($record['container_id'] ?? '')) !== 1) {
            throw $fail('it does not name the container the server was started in');
        }

        if (preg_match('/^[0-9a-f]{32}$/', (string) ($record['marker'] ?? '')) !== 1) {
            throw $fail('it carries no usable launch marker, so the process could not be identified without one');
        }

        $port = $record['port'] ?? null;

        if (! is_int($port) || $port < 1 || $port > 65535) {
            throw $fail('it does not name the port the server was bound to');
        }

        $owner = $record['owner'] ?? null;

        if (! is_array($owner) || ! is_string($owner['host'] ?? null) || ! is_int($owner['pid'] ?? null)) {
            throw $fail('it does not say which Factory process started the server');
        }

        $pid = $record['pid'] ?? null;
        $ticks = $record['start_ticks'] ?? null;

        if ($state === self::RUNNING) {
            if (! is_int($pid) || $pid < 1) {
                throw $fail('it claims a recorded server with no process id');
            }

            if (! is_string($ticks) || preg_match('/^\d+$/', $ticks) !== 1) {
                throw $fail('it claims a recorded server with no process start time, which is what rules out PID reuse');
            }
        }

        return new self(
            workspaceId: $workspaceId,
            containerId: (string) $record['container_id'],
            developmentUser: (string) ($record['development_user'] ?? ''),
            state: $state,
            executable: (string) ($record['executable'] ?? ''),
            directory: (string) ($record['directory'] ?? ''),
            hostname: (string) ($record['hostname'] ?? ''),
            port: $port,
            marker: (string) $record['marker'],
            startedAt: (string) ($record['started_at'] ?? ''),
            owner: [
                'host' => (string) $owner['host'],
                'pid' => (int) $owner['pid'],
                'started_at' => (string) ($owner['started_at'] ?? ''),
            ],
            bootId: is_string($record['boot_id'] ?? null) ? (string) $record['boot_id'] : null,
            pid: is_int($pid) ? $pid : null,
            startTicks: is_string($ticks) ? $ticks : null,
            version: is_string($record['version'] ?? null) ? (string) $record['version'] : null,
            configurationDigest: is_string($record['configuration_sha256'] ?? null)
                ? (string) $record['configuration_sha256']
                : null,
            launchClaim: is_string($record['launch_claim'] ?? null) && str_starts_with($record['launch_claim'], '/')
                ? $record['launch_claim']
                : null,
        );
    }

    public function shortContainerId(): string
    {
        return substr($this->containerId, 0, 12);
    }
}
