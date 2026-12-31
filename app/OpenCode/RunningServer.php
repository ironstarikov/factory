<?php

namespace App\OpenCode;

/**
 * One OpenCode server that is running, as established by looking at it.
 *
 * The distinction this object exists to preserve is the one the feasibility
 * study found the hard way: **a started server is not an engineering-ready
 * server.** The study measured `/api/info` answering 200 at t=44 ms, the
 * default model still reporting `service_starting` at t=995 ms, and the
 * Factory's own provider not appearing in `/api/provider` until t=4457 ms. A
 * readiness check that stops at the first of those will submit prompts to a
 * runtime with no providers.
 *
 * So this says exactly one thing, and says it narrowly: the process the
 * Factory launched is the process that is running, and its authenticated
 * local endpoint answers. It does **not** say that the configuration resolved,
 * that the providers resolved, that a model can be reached, or that any
 * engineering work can be submitted. `engineeringReady` is therefore
 * hard-coded false here rather than left out, because an absent field reads as
 * an oversight and a false one reads as a boundary.
 *
 * Nothing here is a secret, and the one thing that *holds* a secret says so
 * about itself. The server password is generated for one invocation and lives
 * in the ServerConnection below, which cannot be serialised, shows nothing in
 * any diagnostic, and refuses to address or stop any server but the exact one
 * it was opened against. Everything else here is safe to print.
 */
final readonly class RunningServer
{
    public function __construct(
        /** The durable, non-secret claim on this process. */
        public ServerOwnership $ownership,
        /**
         * The authenticated handle on this server, for this invocation.
         *
         * Valid for as long as the invocation that started the server, and
         * bound to that server specifically: a handle left over from a server
         * that has been stopped and replaced is refused rather than
         * re-pointed.
         */
        public ServerConnection $connection,
        /** The version the server itself reported over its own endpoint. */
        public string $version,
        /** The hostname the server itself reported, which is the container's. */
        public string $hostname,
        /** The process id the server itself reported, which must be the one launched. */
        public int $reportedPid,
        /** How long the endpoint took to answer, in milliseconds. */
        public int $readyMs,
        /** Where the server's own log is, inside the container. */
        public string $logPath,
        /** What was verified, in the order it was verified. @var array<int, string> */
        public array $verified = [],
        /**
         * Whether this server is ready to perform engineering work.
         *
         * Always false. Provider resolution, the effective runtime
         * configuration and model reachability are a separate question with a
         * separate answer, and nothing in this milestone establishes any of
         * them.
         */
        public bool $engineeringReady = false,
    ) {}

    public function workspaceId(): string
    {
        return $this->ownership->workspaceId;
    }

    public function pid(): int
    {
        return (int) $this->ownership->pid;
    }

    public function port(): int
    {
        return $this->ownership->port;
    }

    /** The container-local base URL. Reachable only from inside the container. */
    public function url(): string
    {
        return sprintf('http://%s:%d', $this->ownership->hostname, $this->ownership->port);
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->ownership->workspaceId,
            'container_id' => $this->ownership->shortContainerId(),
            'development_user' => $this->ownership->developmentUser,
            'url' => $this->url(),
            'pid' => $this->ownership->pid,
            'version' => $this->version,
            'ready_ms' => $this->readyMs,
            'engineering_ready' => $this->engineeringReady,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
