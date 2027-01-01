<?php

namespace App\OpenCode;

use JsonSerializable;

/**
 * An authenticated handle on one specific running OpenCode server.
 *
 * This is the one place in the Factory where the ephemeral server password
 * lives, and it lives there for exactly as long as the invocation that
 * generated it. The previous milestone deliberately dropped the password the
 * moment a server was verified, which made a started server un-addressable;
 * addressing it is this milestone's whole subject, so the password is retained
 * — and everything else here exists to bound what that retention costs.
 *
 * **It is bound to one server, not to one workspace.** A port is a rendezvous
 * and a PID is recycled, so a handle names the workspace, the container, the
 * kernel boot, the port, the launch marker, the process id and the process
 * start time in clock ticks. All seven are compared against the workspace's
 * own ownership record before the handle is used, which is what makes a
 * *stale* handle — one left over from a server that has since been stopped and
 * replaced — unable to address or stop its successor. Without that comparison
 * a retained password plus a reused port is a loaded gun: the second server in
 * a workspace is authenticated with a different password, but a handle that
 * only knew "workspace X, port 4731" would happily be pointed at it.
 *
 * **It is never written down.** There is no accessor for the password other
 * than the one the transport uses to put it in the Docker client's own
 * environment; describe() does not show it, __debugInfo() does not show it,
 * and serialization of any kind throws rather than quietly producing a
 * document with a credential in it. A connection handle in a queued job
 * payload, a cache entry, a session or a log line is a category error, and the
 * class refuses to be the thing that makes it possible.
 *
 * **It is not a credential store.** The password authenticates the Factory to
 * its own server; the engineering provider keys are a different thing entirely
 * and are not here at all. A transport request delivers the password and
 * nothing else, so an ordinary API call never puts a provider key into a new
 * process.
 */
final class ServerConnection implements JsonSerializable
{
    private function __construct(
        public readonly string $workspaceId,
        public readonly string $containerId,
        /** The development user the server runs as, and transport commands run as. */
        public readonly string $developmentUser,
        /** The container-local interface the server is bound to. */
        public readonly string $hostname,
        public readonly int $port,
        /** The pinned executable inside the container, which is also the transport client. */
        public readonly string $executable,
        /** The server lifecycle's random launch marker for this server. */
        public readonly string $marker,
        /** The server's process id inside the container. */
        public readonly int $pid,
        /** Its start time in clock ticks since boot. */
        public readonly string $startTicks,
        /** The container's kernel boot identity the process id belongs to. */
        public readonly ?string $bootId,
        /** The OpenCode version the server reported. */
        public readonly string $version,
        /**
         * The invocation-scoped server password.
         *
         * Private, with one accessor, and absent from every representation
         * this object has. It is generated per invocation by the server
         * lifecycle, delivered to the server process by name, and delivered to
         * each transport client the same way.
         */
        private readonly string $password,
        /** What using this handle has cost so far. */
        public readonly RequestMeter $requests = new RequestMeter,
        /** Repository authentication the server was started with. @var array<int, string> */
        private readonly array $repositorySecrets = [],
    ) {}

    /**
     * Bind one handle to the server one ownership record describes.
     *
     * Only a record that identifies a specific process can be connected to: a
     * launch whose process identity never arrived is, by construction, a
     * launch nobody can prove they are talking to.
     *
     * @throws OpenCodeException
     */
    public static function to(
        ServerOwnership $ownership,
        string $version,
        string $password,
        array $repositorySecrets = [],
    ): self {
        if (! $ownership->identifiesProcess()) {
            throw OpenCodeException::connectionNotEstablished(
                'the ownership record names a launch and not a process, so there is nothing to authenticate against'
            );
        }

        if ($password === '' || strlen($password) < 32) {
            throw OpenCodeException::invalidServerPassword('it is shorter than the 32 characters a generated one has');
        }

        return new self(
            workspaceId: $ownership->workspaceId,
            containerId: $ownership->containerId,
            developmentUser: $ownership->developmentUser,
            hostname: $ownership->hostname,
            port: $ownership->port,
            executable: $ownership->executable,
            marker: $ownership->marker,
            pid: (int) $ownership->pid,
            startTicks: (string) $ownership->startTicks,
            bootId: $ownership->bootId,
            version: $version,
            password: $password,
            repositorySecrets: $repositorySecrets,
        );
    }

    /**
     * Whether this handle still describes the server one record names.
     *
     * Every field, compared in full and with hash_equals for the ones that
     * carry identity. A single difference means this handle belongs to a
     * server that is no longer the workspace's, and the only correct response
     * is to refuse — never to re-point the handle at whatever is there now.
     */
    public function matches(ServerOwnership $ownership): bool
    {
        return $ownership->identifiesProcess()
            && hash_equals($this->workspaceId, $ownership->workspaceId)
            && hash_equals($this->containerId, $ownership->containerId)
            && hash_equals($this->marker, $ownership->marker)
            && hash_equals($this->executable, $ownership->executable)
            && hash_equals($this->startTicks, (string) $ownership->startTicks)
            && hash_equals((string) $this->bootId, (string) $ownership->bootId)
            && $this->pid === (int) $ownership->pid
            && $this->port === $ownership->port
            && $this->hostname === $ownership->hostname;
    }

    /**
     * Why this handle does not describe the server one record names, as one
     * sentence, or null when it does.
     */
    public function mismatch(ServerOwnership $ownership): ?string
    {
        if ($this->matches($ownership)) {
            return null;
        }

        if (! hash_equals($this->workspaceId, $ownership->workspaceId)) {
            return sprintf(
                'this connection was opened against workspace %s and the record belongs to workspace %s',
                $this->workspaceId,
                $ownership->workspaceId,
            );
        }

        if (! hash_equals($this->containerId, $ownership->containerId)) {
            return sprintf(
                'this connection was opened against container %s and the workspace now records container %s',
                substr($this->containerId, 0, 12),
                $ownership->shortContainerId(),
            );
        }

        if (! $ownership->identifiesProcess()) {
            return 'the workspace now records a launch without a process identity, which is not a server anything can '
                .'be connected to';
        }

        return sprintf(
            'this connection was opened against process %d on port %d and the workspace now records process %d on '
                .'port %d, so it addresses a server that is no longer this workspace\'s',
            $this->pid,
            $this->port,
            (int) $ownership->pid,
            $ownership->port,
        );
    }

    /** The container-local base URL. Reachable only from inside the container. */
    public function url(): string
    {
        return sprintf('http://%s:%d', $this->hostname, $this->port);
    }

    /**
     * The password, for the one caller that delivers it by name.
     *
     * Its value goes into the environment of the Docker *client* process and
     * the variable is named — never written — on the command line.
     */
    public function password(): string
    {
        return $this->password;
    }

    /**
     * What this server was given that is in no configuration, and that must
     * never be recorded.
     *
     * @return array<int, string>
     */
    public function secrets(): array
    {
        return [$this->password, ...$this->repositorySecrets];
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => substr($this->containerId, 0, 12),
            'development_user' => $this->developmentUser,
            'url' => $this->url(),
            'pid' => $this->pid,
            'version' => $this->version,
            // Its presence is operationally meaningful and its value never is.
            'password' => 'held in memory for this invocation only',
        ];
    }

    /** Keep the password out of var_dump, print_r and any stack trace. */
    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /**
     * Serialization is refused outright, in every form PHP offers.
     *
     * A connection handle that can be serialized is a password that can be
     * written to a queue payload, a cache entry, a session or a failed-job
     * record, and none of those has an expiry that matches an invocation. The
     * handle is therefore deliberately impossible to persist, and anything
     * that tries fails loudly rather than succeeding quietly.
     *
     * @throws OpenCodeException
     */
    public function __serialize(): array
    {
        throw OpenCodeException::connectionNotSerialisable();
    }

    /** @throws OpenCodeException */
    public function __sleep(): array
    {
        throw OpenCodeException::connectionNotSerialisable();
    }

    /** @throws OpenCodeException */
    public function jsonSerialize(): mixed
    {
        throw OpenCodeException::connectionNotSerialisable();
    }

    /** @throws OpenCodeException */
    public function __unserialize(array $data): void
    {
        throw OpenCodeException::connectionNotSerialisable();
    }
}
