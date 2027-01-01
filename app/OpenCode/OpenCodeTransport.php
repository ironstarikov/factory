<?php

namespace App\OpenCode;

use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Authenticated communication with one already-running Factory-owned OpenCode
 * server.
 *
 * ## The transport, and why it is this one
 *
 * Requests reach the server through **`docker exec` into the workspace's own
 * container, addressing `127.0.0.1` inside it, with the pinned OpenCode
 * executable as the HTTP client**. No port is published, no network service is
 * introduced, no bridge address is used and nothing is installed.
 *
 * The client is the pinned executable because it is the only HTTP client that
 * is guaranteed to be there. A development container is the repository's own
 * image, and the Factory does not get to impose dependencies on it: of the
 * images on the development host, one shipped curl, two were Alpine with
 * busybox wget and no curl, and one was Debian slim with neither curl, wget
 * nor nc. The executable the Factory itself installs — digest-verified,
 * version-pinned, already root-owned in /opt/factory/bin — is present by
 * construction in every prepared container, and it was exercised identically
 * in a glibc container with curl and in a musl container without it.
 *
 * It is always addressed with `--server`. Omitting it is how an `opencode`
 * invocation registers a persistent background service on a random port,
 * holding whatever credentials were in that environment, after the Factory
 * believes the invocation is over. That is the documented default and it is a
 * credential-lifetime hazard, so the flag is not a convenience here.
 *
 * ## What the native client reports, and what it does not
 *
 * Measured against the real 2.7.0 executable, against a real server and
 * against a controlled HTTP server that could answer any status on demand:
 *
 * - Methods, path and query parameters, JSON request bodies and request
 *   headers all work.
 * - Every response **outside** 2xx is reported exactly, as `HTTP <code>
 *   <reason>` on standard error, with the response body still on standard
 *   output: 400, 401, 403, 404, 429 and 500 were each confirmed against the
 *   code the server actually sent.
 * - Every response **inside** 2xx is reported as nothing at all. 200, 201 and
 *   204 are indistinguishable; the client prints no code, and `--print-logs
 *   --log-level all` prints no code either.
 * - Native SSE streams incrementally through the same channel, in real chunks,
 *   with heartbeats.
 * - Every call makes **two** HTTP requests: an unsolicited `GET /api/info`
 *   version handshake, then the actual request. A wrong password is rejected
 *   during the handshake, which is why authentication failure arrives as an
 *   English sentence and not as a 401 from the request itself.
 *
 * So this reports a status it observed and refuses to invent one it did not:
 * a successful response arrives as `successful: true` with a null status,
 * never as a fabricated 200. Against OpenCode 2.7.0 that costs nothing — every
 * successful route measured answered 200 — but "the pinned server happens to
 * only ever say 200" is a fact about the server and not a status report, and
 * conflating them is how a transport starts lying quietly.
 *
 * Authentication failure is recognised structurally rather than by its prose:
 * the client exits non-zero, prints no `HTTP <code>` line at all, and the
 * server it was pointed at is one the Factory has just proved is running. That
 * combination is reported as a rejected password. The sentence itself is also
 * matched, because when it is there it is the stronger signal, but nothing
 * depends on it alone — the stack trace that accompanies it differs between
 * the glibc and musl builds of the very same release.
 *
 * ## Credentials
 *
 * A transport command carries the server password and **no provider
 * credential at all**. The server already holds the keys it needs, in its own
 * process, for as long as it runs; copying them into every short-lived client
 * beside it would widen a credential's exposure for nothing. The password
 * itself travels in the Docker client's own environment, named and never
 * written, so it is in no argument list on the host or in the container.
 *
 * Request bodies are delivered on standard input and assembled inside the
 * container, so a prompt or a repository fragment never appears in the host
 * process table. Neither request nor response bodies are ever logged: OpenCode's
 * own configuration routes resolve provider API keys into their responses, so
 * a transport that logged bodies by default would publish engineering
 * credentials the first time anything read the effective configuration.
 *
 * ## What is deliberately absent
 *
 * No retries, of any kind, ever — a retried POST against a session API is a
 * duplicated prompt. No connection pool, because there is no connection to
 * pool. No SDK: there is no method per route, no model of a session, no event
 * taxonomy and no response schema. And no recovery: a stale connection handle
 * is refused, never re-pointed.
 */
class OpenCodeTransport
{
    /**
     * The non-secret marker every transport process carries.
     *
     * A different name from the server lifecycle's own marker, and that
     * difference is load-bearing: terminating every process carrying a
     * transport marker must not be able to reach the server those processes
     * were talking to, and the name is the only thing standing between those
     * two outcomes.
     */
    public const MARKER = 'FACTORY_OPENCODE_TRANSPORT';

    public function __construct(
        private readonly OpenCodeConfiguration $configuration,
        private readonly DevContainers $containers,
        private readonly ContainerProcesses $processes,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Requests
    |--------------------------------------------------------------------------
    */

    /**
     * One authenticated request to the connected server.
     *
     * Bounded: the host-side client has a deadline, and a client that overruns
     * it is terminated inside the container before the failure is reported,
     * because a "docker exec" that timed out leaves its in-container process
     * running.
     *
     * @param  string  $method  An HTTP method, in upper case.
     * @param  string  $path  An absolute API path, without a query string.
     * @param  array<string, scalar>  $query  Query parameters, appended and encoded here.
     * @param  array<mixed>|null  $body  A JSON request body, when the method takes one.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function request(
        PreparedWorkspace $prepared,
        ServerConnection $connection,
        string $method,
        string $path,
        array $query = [],
        ?array $body = null,
        ?int $timeout = null,
    ): OpenCodeResponse {
        $startedAt = hrtime(true);

        try {
            return $this->send($prepared, $connection, $method, $path, $query, $body, $timeout);
        } finally {
            $connection->requests->record($startedAt);
        }
    }

    /**
     * @param  array<string, scalar>  $query
     * @param  array<mixed>|null  $body
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function send(
        PreparedWorkspace $prepared,
        ServerConnection $connection,
        string $method,
        string $path,
        array $query,
        ?array $body,
        ?int $timeout,
    ): OpenCodeResponse {
        $this->confirmConnection($prepared, $connection);

        $method = $this->requireMethod($method);
        $target = $this->requireTarget($path, $query);
        $payload = $body === null ? null : $this->encode($body);
        $marker = $this->marker();
        $deadline = $this->requestTimeout($timeout);

        $startedAt = hrtime(true);

        try {
            $result = $this->configuration->executeWithEnvironment(
                $prepared,
                ['sh', '-c', self::REQUEST, 'sh',
                    $connection->executable,
                    $connection->url(),
                    $method,
                    $target,
                    $payload === null ? 'no' : 'yes',
                ],
                $this->configuration->transportEnvironment($connection->password()),
                $deadline,
                settings: [self::MARKER => $marker],
                input: $payload,
            );
        } catch (WorkspaceException $e) {
            // A deadline the host-side client overran leaves a client reading
            // inside the container, because killing a "docker exec" does not
            // stop what it started. It is terminated here, by this request's
            // own marker, before the failure is reported — and that happens
            // for every way the command failed, not only for a timeout, since
            // a Docker client that died for any reason leaves the same
            // orphan.
            $swept = $this->terminateMarked($prepared, $connection, $marker);

            if ($e->type !== 'operation_timed_out') {
                // Docker itself could not run the command: a container that is
                // gone, a daemon that is not there. That is not a request the
                // server declined.
                throw OpenCodeException::transportUnavailable($method, $path, $swept['state'] === 'terminated');
            }

            throw OpenCodeException::transportTimedOut($method, $path, $deadline, $swept['state'] === 'terminated');
        }

        $elapsed = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        return $this->interpret($method, $path, $result->exitCode, $result->output, $result->errorOutput, $elapsed);
    }

    /**
     * Turn what the native client did into a response, or into a transport
     * failure.
     *
     * @throws OpenCodeException
     */
    private function interpret(
        string $method,
        string $path,
        int $exitCode,
        string $output,
        string $errorOutput,
        int $elapsedMs,
    ): OpenCodeResponse {
        $reported = self::reportedStatus($errorOutput);

        if ($exitCode === 0) {
            // Exit zero is 2xx and nothing finer. A reported code alongside it
            // would mean the client changed its contract under a pinned
            // version, which is worth refusing rather than averaging out.
            return new OpenCodeResponse(
                method: $method,
                path: $path,
                successful: true,
                status: $reported['status'],
                reason: $reported['reason'],
                body: $output,
                elapsedMs: $elapsedMs,
            );
        }

        if ($reported['status'] !== null) {
            return new OpenCodeResponse(
                method: $method,
                path: $path,
                successful: false,
                status: $reported['status'],
                reason: $reported['reason'],
                body: $output,
                elapsedMs: $elapsedMs,
            );
        }

        // No status at all and a non-zero exit: the request never reached the
        // route. The client's own handshake failed, and the two ways that
        // happens are the two things this distinguishes.
        throw self::clientFailure($method, $path, $errorOutput);
    }

    /**
     * The exact status the client reported, when it reported one.
     *
     * Only the structured line is read. The rest of standard error is prose —
     * version warnings, and a stack trace whose contents differ between the
     * glibc and musl builds of one release — and nothing is parsed out of it.
     *
     * @return array{status: int|null, reason: string|null}
     */
    private static function reportedStatus(string $errorOutput): array
    {
        if (preg_match('/^HTTP (\d{3})(?:[ \t]+(.+))?$/m', $errorOutput, $matches) !== 1) {
            return ['status' => null, 'reason' => null];
        }

        $reason = trim((string) ($matches[2] ?? ''));

        return [
            'status' => (int) $matches[1],
            'reason' => $reason === '' ? null : $reason,
        ];
    }

    /**
     * Why a client that reported no status failed.
     *
     * Authentication is recognised structurally — a non-zero exit with no
     * status line, against a server the Factory has just confirmed is running,
     * is a handshake the server refused — and the sentence is matched as
     * corroboration rather than as the test. Nothing else here reads what the
     * subprocess said.
     */
    private static function clientFailure(string $method, string $path, string $errorOutput): OpenCodeException
    {
        if (str_contains($errorOutput, 'rejected the password') || str_contains($errorOutput, 'requires a password')) {
            return OpenCodeException::transportAuthenticationRejected(
                'the server refused the password this invocation authenticates with, during the version handshake the '
                    .'native client makes before every request'
            );
        }

        if (str_contains($errorOutput, 'ECONNREFUSED') || str_contains($errorOutput, 'Could not reach server')) {
            return OpenCodeException::transportUnreachable($method, $path, 'nothing was listening on its endpoint');
        }

        return OpenCodeException::transportUnreachable(
            $method,
            $path,
            'the client exited without reporting a status, so the request is not established to have reached the '
                .'server at all. Its output is deliberately not quoted here'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Streaming
    |--------------------------------------------------------------------------
    */

    /**
     * Subscribe to one native SSE route and consume it incrementally.
     *
     * The returned stream owns a transport subprocess in the container and the
     * caller owns closing it. Closing terminates that subprocess and nothing
     * else: not the server, not a session, not any engineering work.
     *
     * No deadline is imposed on the subscription itself. The only bound is an
     * *idle* one — a stream that has produced no byte at all for the
     * configured interval is declared timed out — because a stream has no
     * natural length and the native feed emits heartbeats precisely so that
     * "quiet" and "gone" can be told apart.
     *
     * @param  array<string, scalar>  $query
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function stream(
        PreparedWorkspace $prepared,
        ServerConnection $connection,
        string $path,
        array $query = [],
        ?int $idleTimeout = null,
    ): OpenCodeStream {
        $this->confirmConnection($prepared, $connection);

        $target = $this->requireTarget($path, $query);
        $marker = $this->marker();

        $process = $this->configuration->streamWithEnvironment(
            $prepared,
            ['sh', '-c', self::STREAM, 'sh',
                $connection->executable,
                $connection->url(),
                $target,
            ],
            $this->configuration->transportEnvironment($connection->password()),
            settings: [self::MARKER => $marker],
        );

        return new OpenCodeStream(
            process: $process,
            path: $path,
            marker: $marker,
            idleTimeout: max(1, $idleTimeout ?? $this->streamIdleTimeout()),
            terminator: fn (): array => $this->terminateMarked($prepared, $connection, $marker),
            maxFrameBytes: $this->streamMaxFrameBytes(),
        );
    }

    /**
     * Terminate every process in the container carrying one transport marker,
     * and establish that none remains.
     *
     * The same sweep-and-signal the server lifecycle uses, pointed at a
     * different marker variable, so it can only ever reach this transport's
     * own processes. Each candidate is re-identified inside the container
     * immediately before it is signalled; a process that fails any identity
     * requirement is reported and never signalled.
     *
     * Failures are reported, never raised. It is called from stream closure
     * and from the timeout path, and both of those already have something to
     * say.
     *
     * @return array{state: string, because: string}
     */
    private function terminateMarked(
        PreparedWorkspace $prepared,
        ServerConnection $connection,
        string $marker,
    ): array {
        try {
            $sweep = $this->processes->sweep(
                $prepared,
                self::MARKER,
                $marker,
                $connection->executable,
                $this->commandTimeout(),
            );

            if ($sweep['state'] !== 'swept') {
                return ['state' => 'unknown', 'because' => $sweep['because']];
            }

            if ($sweep['pids'] === []) {
                return [
                    'state' => 'terminated',
                    'because' => 'no process in the container carries this transport\'s marker',
                ];
            }

            $terminated = [];

            foreach ($sweep['pids'] as $pid) {
                if ($pid === $connection->pid) {
                    // Structurally impossible — the server carries a different
                    // marker variable — and refused anyway, because the one
                    // thing a transport sweep must never do is signal the
                    // server it was talking to.
                    return [
                        'state' => 'unknown',
                        'because' => sprintf(
                            'the sweep returned the server\'s own process %d, which a transport marker cannot '
                                .'identify, so nothing was signalled',
                            $pid,
                        ),
                    ];
                }

                $outcome = $this->processes->terminate(
                    $prepared,
                    $pid,
                    null,
                    self::MARKER,
                    $marker,
                    $connection->executable,
                    $this->streamShutdownTimeout(),
                );

                if ($outcome['state'] !== 'terminated') {
                    return ['state' => 'unknown', 'because' => $outcome['because']];
                }

                $terminated[] = $pid;
            }

            $after = $this->processes->sweep(
                $prepared,
                self::MARKER,
                $marker,
                $connection->executable,
                $this->commandTimeout(),
            );

            if ($after['state'] !== 'swept' || $after['pids'] !== []) {
                return ['state' => 'unknown', 'because' => $after['because']];
            }

            return [
                'state' => 'terminated',
                'because' => sprintf(
                    'transport process(es) %s were terminated and the container carries nothing with this '
                        .'transport\'s marker any more',
                    implode(', ', $terminated),
                ),
            ];
        } catch (WorkspaceException) {
            return [
                'state' => 'unknown',
                'because' => 'the container could not be reached to terminate this transport\'s processes',
            ];
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The connection
    |--------------------------------------------------------------------------
    */

    /**
     * Refuse a handle that does not describe this workspace's current server.
     *
     * Two checks, and both are about the same hazard. The container is
     * re-confirmed with Docker, because a PID means nothing outside the
     * container it was recorded in. And the handle is compared against the
     * workspace's own ownership record in full, because a retained password
     * plus a reused port is exactly how a stale handle ends up addressing — or
     * stopping — the server that replaced the one it was opened against.
     *
     * Nothing is ever re-pointed. A handle whose server is gone is refused;
     * the caller starts a server of its own or does without.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function confirmConnection(PreparedWorkspace $prepared, ServerConnection $connection): void
    {
        if (! hash_equals($connection->workspaceId, $prepared->workspaceId())) {
            throw OpenCodeException::staleConnection(sprintf(
                'this connection belongs to workspace %s and was used against workspace %s',
                $connection->workspaceId,
                $prepared->workspaceId(),
            ));
        }

        $this->containers->confirmPreparedContainer($prepared);

        if (! hash_equals($connection->containerId, $prepared->containerId)) {
            throw OpenCodeException::staleConnection(sprintf(
                'this connection was opened against container %s and this environment is container %s',
                substr($connection->containerId, 0, 12),
                $prepared->shortContainerId(),
            ));
        }

        $ownership = $this->ownership($prepared);

        if ($ownership === null) {
            throw OpenCodeException::staleConnection(
                'this workspace no longer records an OpenCode server, so the server this connection was opened '
                    .'against has been stopped'
            );
        }

        $mismatch = $connection->mismatch($ownership);

        if ($mismatch !== null) {
            throw OpenCodeException::staleConnection($mismatch);
        }
    }

    /**
     * The workspace's own ownership record, read the same way the server
     * lifecycle writes it.
     *
     * @throws OpenCodeException
     */
    private function ownership(PreparedWorkspace $prepared): ?ServerOwnership
    {
        $path = $prepared->workspace->path.DIRECTORY_SEPARATOR.'opencode'.DIRECTORY_SEPARATOR.'server.json';

        if (! is_file($path)) {
            return null;
        }

        $record = json_decode((string) @file_get_contents($path), true);

        if (! is_array($record)) {
            throw OpenCodeException::serverRecordNotReadable('it is not readable as JSON');
        }

        return ServerOwnership::fromArray($record, $prepared->workspaceId());
    }

    /*
    |--------------------------------------------------------------------------
    | Request shape
    |--------------------------------------------------------------------------
    */

    /** @throws OpenCodeException */
    private function requireMethod(string $method): string
    {
        if (preg_match('/^(GET|POST|PUT|PATCH|DELETE|HEAD)$/', $method) !== 1) {
            throw OpenCodeException::invalidTransportRequest(sprintf('[%s] is not an HTTP method this transport sends', $method));
        }

        return $method;
    }

    /**
     * The request target: an absolute API path with its query string appended.
     *
     * The path is refused unless it is a plain absolute path under "/api".
     * There is no base-URL joining, no relative resolution and no caller-built
     * query string: a query is given as parameters and encoded here, so no
     * caller can place a second one, an anchor or a control character into the
     * target.
     *
     * @param  array<string, scalar>  $query
     *
     * @throws OpenCodeException
     */
    private function requireTarget(string $path, array $query): string
    {
        if (preg_match('#^/api(/[A-Za-z0-9._~:@\-/%*]*)?$#', $path) !== 1) {
            throw OpenCodeException::invalidTransportRequest(sprintf(
                '[%s] is not an absolute OpenCode API path. A path begins with "/api", carries no query string and no '
                    .'host',
                $path,
            ));
        }

        if ($query === []) {
            return $path;
        }

        $pairs = [];

        foreach ($query as $name => $value) {
            if (preg_match('/^[A-Za-z0-9_.\-]+$/', (string) $name) !== 1) {
                throw OpenCodeException::invalidTransportRequest(sprintf('[%s] is not a usable query parameter name', (string) $name));
            }

            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }

            $pairs[] = rawurlencode((string) $name).'='.rawurlencode((string) $value);
        }

        return $path.'?'.implode('&', $pairs);
    }

    /**
     * One JSON request body.
     *
     * Encoded here rather than accepted as a string, so a caller cannot hand
     * the transport something that is not JSON and discover it as a 400 from
     * the far end.
     *
     * @param  array<mixed>  $body
     *
     * @throws OpenCodeException
     */
    private function encode(array $body): string
    {
        $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($encoded === false) {
            throw OpenCodeException::invalidTransportRequest('its body could not be encoded as JSON');
        }

        return $encoded;
    }

    /** A fresh non-secret marker for one request or one stream. */
    private function marker(): string
    {
        return bin2hex(random_bytes(16));
    }

    /*
    |--------------------------------------------------------------------------
    | Settings
    |--------------------------------------------------------------------------
    */

    private function requestTimeout(?int $timeout): int
    {
        return max(1, $timeout ?? (int) config('factory.opencode.transport.request_timeout'));
    }

    private function streamIdleTimeout(): int
    {
        return max(1, (int) config('factory.opencode.transport.stream_idle_timeout'));
    }

    private function streamMaxFrameBytes(): int
    {
        return max(1024, (int) config('factory.opencode.transport.stream_max_frame_bytes'));
    }

    private function streamShutdownTimeout(): int
    {
        return max(1, (int) config('factory.opencode.transport.stream_shutdown_timeout'));
    }

    private function commandTimeout(): int
    {
        return max(1, (int) config('factory.opencode.server.command_timeout'));
    }

    /*
    |--------------------------------------------------------------------------
    | The container-side clients
    |--------------------------------------------------------------------------
    |
    | POSIX shell, and in both cases the shell "exec"s the pinned executable so
    | that the process the Factory may later have to identify is the executable
    | itself and not a shell wrapping it. The password is read by the client
    | from its own environment and is in no argument list; a request body is
    | read from standard input and assembled here, so it is in no argument list
    | on the *host* either.
    |
    */

    private const REQUEST = <<<'SH'
        bin=$1; server=$2; method=$3; target=$4; hasbody=$5
        if [ "$hasbody" = yes ]; then
            body=$(cat)
            exec "$bin" api --server "$server" "$method" "$target" -d "$body"
        fi
        exec "$bin" api --server "$server" "$method" "$target"
        SH;

    private const STREAM = <<<'SH'
        bin=$1; server=$2; target=$3
        exec "$bin" api --server "$server" GET "$target"
        SH;
}
