<?php

namespace App\OpenCode;

use App\Execution\WorkspaceOwnership;
use App\Workspaces\CommandResult;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * The Factory's OpenCode 2 server process lifecycle.
 *
 * One component with one job: start a private OpenCode server inside a
 * workspace's own prepared container, own the process it started, prove it is
 * that process, and stop it.
 *
 * What is deliberately absent is most of what a "server manager" usually
 * contains. There is no connection pool, no session API, no event
 * interpretation, no supervisor, no health-check scheduler, no restart policy,
 * no reconciliation job and no database table. The one HTTP request this file
 * makes is still "GET /api/info", because without it a started *process*
 * cannot be distinguished from a started *server*, and that is the narrowest
 * question whose answer the lifecycle actually needs; it no longer makes that
 * request itself. The authenticated client is OpenCodeTransport, which is the
 * Factory's only one, so the startup probe and every later API call are the
 * same code path rather than two HTTP implementations that can drift.
 *
 * Seven rules shape the implementation, and each of them is a thing the
 * feasibility study got wrong before it got right:
 *
 * - **A started server is not a ready server.** `/api/info` answered 200 at
 *   44 ms while the default model still reported `service_starting` at 995 ms
 *   and the Factory's own provider did not appear until 4457 ms. So this
 *   reports a *running* server and says in as many words that it is not an
 *   engineering-ready one.
 * - **Ownership is written before the thing it owns exists.** The record goes
 *   down before the launch, carrying the container, the port and a random
 *   launch marker, because the interval between a process existing and the
 *   Factory knowing its PID is exactly where an interruption does the most
 *   damage.
 * - **Identity is four facts, not a PID.** The pinned executable as argv[0],
 *   the development user's uid, the recorded start time in clock ticks, and
 *   the launch marker in the process environment. PIDs are recycled; a
 *   lifecycle that signals a PID it has not re-identified is a lifecycle that
 *   eventually kills something else.
 * - **Absence is established, never inferred.** A probe that failed is not a
 *   server that is gone. Every uncertain answer here is its own reported
 *   failure, and every uncertain answer refuses the next start.
 * - **A launch that did not answer has not failed.** Docker was measured
 *   performing one after the client that asked for it had been given up on and
 *   the container had been swept clear. So a launch has to claim a directory
 *   before it does anything, and one that was not seen to finish is over only
 *   once that claim has been taken from it, or nothing is performing it.
 * - **Nothing is reclaimed.** An orphan is reported for a human decision. The
 *   study showed that killing the host-side Docker client does not stop the
 *   in-container process, so an orphan may be a server with live engineering
 *   work attached, and adopting one automatically would attach that work to a
 *   process that never started it.
 * - **The password never lands anywhere durable.** It is generated per
 *   invocation, delivered to the process by name through the Docker client's
 *   own environment, and delivered to every transport client the same way. It
 *   is in no argument list, no ownership record and no log. It is now retained
 *   — in memory, inside the ServerConnection this start returns, for the
 *   lifetime of the owning invocation — because a server nothing can address
 *   is a server nothing can use. What bounds that retention is the handle
 *   itself: it cannot be serialised, it shows nothing in any diagnostic, and
 *   it is bound to one workspace, one container, one port, one launch marker,
 *   one process id and one process start time, all of which are re-checked
 *   against the workspace's own record before it is used or honoured by a
 *   stop.
 */
class OpenCodeServer
{
    /** Where the Factory's workspace-side OpenCode metadata lives, beside the checkout. */
    private const DIRECTORY = 'opencode';

    /** The workspace's server ownership record. */
    private const RECORD = 'server.json';

    /**
     * The non-secret launch marker variable.
     *
     * Delivered inline, where it appears in the host process table, because
     * that is exactly what it is for: it is a random identifier, not a
     * credential, and its whole value lies in being readable from
     * "/proc/<pid>/environ" by a process that knows nothing else about the
     * server it is looking for.
     */
    public const MARKER = 'FACTORY_OPENCODE_SERVER';

    /** The server's own output, inside the container, under the Factory's state root. */
    private const LOG = 'factory-server.log';

    /** What a launch has to create before it may launch anything, beside the log and named after its marker. */
    private const CLAIM = 'factory-launch-';

    /** How many ports are offered to the container's free-port check at once. */
    private const PORT_CANDIDATES = 8;

    public function __construct(
        private readonly OpenCodeInstallation $installation,
        private readonly OpenCodeConfiguration $configuration,
        private readonly DevContainers $containers,
        private readonly ContainerProcesses $processes,
        private readonly OpenCodeTransport $transport,
        private readonly ExecutionHolds $holds,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Starting
    |--------------------------------------------------------------------------
    */

    /**
     * Start one private OpenCode server in one prepared environment.
     *
     * Bounded and non-interactive throughout: every container command has a
     * deadline, the readiness wait has a deadline, nothing prompts, nothing
     * retries a failed start, and nothing waits behind another process.
     *
     * The order is load-bearing, and it is **not** the order the previous
     * milestone used. That one verified the installed runtime, read the
     * installed configuration and resolved the invocation's credentials
     * *before* taking the workspace lock, which left a window where another
     * process could install a different runtime, reinstall a different
     * configuration, or change the credential selection those checks had just
     * approved — and the server would then launch against prerequisites that
     * had been verified and were no longer true. Only the container
     * confirmation and the first claim read happen outside the lock now, both
     * of which are re-done inside it; **every prerequisite a launch depends on
     * is established under workspace coordination**, which is the only place
     * where establishing it means anything.
     *
     * Inside the lock the sequence is: read the claim again, verify the
     * installed runtime, verify the installed configuration, resolve the
     * engineering credentials for the selected agent and providers, refuse any
     * stray OpenCode process, and only then generate a password and launch.
     * Credentials are still resolved before a process exists, so a missing
     * engineering key fails before anything is running — it is now resolved
     * against the configuration this launch will actually use rather than
     * against whatever was installed a moment earlier.
     *
     * @param  array<int, string>|null  $providers  An explicit administrator-approved provider set.
     * @param  PublishingGrant|null  $publishing  The permission to publish, when this invocation has one. The only way a repository token is ever delivered.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function start(
        PreparedWorkspace $prepared,
        ?string $agent = null,
        ?array $providers = null,
        ?PublishingGrant $publishing = null,
    ): RunningServer {
        $version = null;

        try {
            $this->containers->confirmPreparedContainer($prepared);

            // Before anything else at all. A workspace whose container's
            // execution state could not be established is a workspace that may
            // have an engineering agent still running in it, and starting a
            // second server onto the same native data directory is the exact
            // thing that must not happen while that is unresolved.
            $this->holds->refuse($prepared);

            // Before anything that asserts no OpenCode is running. Runtime
            // verification refuses *any* running OpenCode process, by design
            // and for good reason — so asking it first would describe this
            // workspace's own recorded server as somebody else's stray
            // daemon, and tell an operator to go and find something that is
            // written down two directories away. The claim is read first so a
            // second start is refused as what it is.
            $this->refuseExistingClaim($prepared);

            return WorkspaceLock::hold(
                dirname($this->recordPath($prepared)),
                fn () => OpenCodeException::serverBusy($prepared->workspaceId()),
                function () use ($prepared, $agent, $providers, $publishing, &$version): RunningServer {
                    // Read again under the lock: the first reads were before
                    // it, and a hold or a claim that appeared in between is the
                    // race this exists to lose safely.
                    $this->holds->refuse($prepared);
                    WorkspaceOwnership::refuse($prepared);
                    $this->refuseExistingClaim($prepared);

                    $runtime = $this->installation->inspect($prepared);

                    if ($runtime === null) {
                        throw OpenCodeException::runtimeNotInstalled($prepared->workspaceId());
                    }

                    $version = $runtime->version;

                    $configured = $this->configuration->inspect($prepared);

                    if ($configured === null) {
                        throw OpenCodeException::configurationNotInstalled($prepared->workspaceId());
                    }

                    // Resolved here, against the configuration just verified,
                    // rather than before the lock against whatever was
                    // installed then. A credential selection is a statement
                    // about a configuration, and the two have to be read
                    // together or neither of them means anything.
                    $environment = $this->configuration->environmentFor($agent, $providers);

                    if ($publishing !== null) {
                        // The token goes to a runtime under this grant's own
                        // policies or it goes nowhere.
                        if ($configured->configurationDigest !== $this->configuration->approved($publishing, $agent)->installedDigest()) {
                            throw OpenCodeException::publishingNotAuthorised(
                                'the configuration in the container is not the one this publishing was authorised under'
                            );
                        }

                        $environment = $environment->withPublishing($publishing);
                    }

                    // No OpenCode process at all may be running: an unrecorded
                    // one is not the Factory's to own, and a second server on
                    // the same native data directory merges both workspaces'
                    // sessions under one project.
                    $this->installation->confirmNoRuntimeRunning($prepared);

                    try {
                        return $this->launch($prepared, $runtime, $configured, $environment, $publishing?->secrets() ?? []);
                    } catch (OpenCodeException|WorkspaceException $e) {
                        $this->holdWhatIsStillClaimed($prepared, $e);

                        throw $e;
                    }
                },
            );
        } catch (OpenCodeException $e) {
            throw $e
                ->during('server')
                ->forRelease($version)
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * Launch, record, and verify one server.
     *
     * @param  array<int, string>  $repositorySecrets  What evidence must never hold, beside the credentials the configuration names.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function launch(
        PreparedWorkspace $prepared,
        InstalledRuntime $runtime,
        RuntimeConfiguration $configured,
        InvocationEnvironment $environment,
        array $repositorySecrets,
    ): RunningServer {
        $preflight = $this->preflight($prepared);
        $marker = bin2hex(random_bytes(16));
        $logPath = $this->logPath();

        $ownership = new ServerOwnership(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            developmentUser: $prepared->remoteUser,
            state: ServerOwnership::STARTING,
            executable: $runtime->path,
            directory: $prepared->containerWorkspaceFolder,
            hostname: $this->hostname(),
            port: $preflight['port'],
            marker: $marker,
            startedAt: now()->toIso8601String(),
            owner: [
                'host' => (string) gethostname(),
                'pid' => getmypid() === false ? 0 : (int) getmypid(),
                'started_at' => now()->toIso8601String(),
            ],
            bootId: $preflight['boot'],
            version: $runtime->version,
            configurationDigest: $configured->configurationDigest,
            launchClaim: dirname($logPath).'/'.self::CLAIM.$marker,
        );

        // Written before the launch, and this is the whole reason the marker
        // exists: from here on, an interruption leaves behind enough to find
        // and identify whatever the next line started.
        $this->writeRecord($prepared, $ownership);

        $password = bin2hex(random_bytes(32));
        $launching = $environment->withServerPassword($password);

        $startedAt = hrtime(true);

        try {
            $launched = $this->execute($prepared, $launching, $marker, ['sh', '-c', <<<'SH'
                bin=$1; dir=$2; host=$3; port=$4; log=$5; claim=$6
                # Before anything else. This may be running long after the Factory
                # gave up on it, and then the claim is already taken.
                if ! mkdir "$claim" 2>/dev/null; then
                    if [ -d "$claim" ]; then printf 'launch=revoked\n'; else printf 'launch=no_claim\n'; fi
                    exit 0
                fi
                # Present only for an invocation authorised to publish.
                if [ -n "${FACTORY_REPOSITORY_TOKEN:-}" ]; then
                    GH_TOKEN=$FACTORY_REPOSITORY_TOKEN; export GH_TOKEN; unset FACTORY_REPOSITORY_TOKEN
                fi
                cd "$dir" 2>/dev/null || { printf 'launch=no_directory\n'; exit 0; }
                : > "$log" 2>/dev/null || { printf 'launch=no_log\n'; exit 0; }
                if command -v nohup >/dev/null 2>&1; then
                    nohup "$bin" serve --hostname "$host" --port "$port" >"$log" 2>&1 </dev/null &
                else
                    "$bin" serve --hostname "$host" --port "$port" >"$log" 2>&1 </dev/null &
                fi
                pid=$!
                # Long enough for an outright refusal — a bound port, a missing
                # executable, an unreadable configuration — to have happened.
                sleep 1
                if [ ! -d "/proc/$pid" ]; then printf 'launch=died\npid=%s\n' "$pid"; exit 0; fi
                line=$(cat "/proc/$pid/stat" 2>/dev/null) || { printf 'launch=unreadable\npid=%s\n' "$pid"; exit 0; }
                rest=${line##*') '}
                state=$(printf '%s' "$rest" | cut -d' ' -f1)
                if [ "$state" = Z ]; then printf 'launch=died\npid=%s\n' "$pid"; exit 0; fi
                printf 'launch=ok\npid=%s\nticks=%s\n' "$pid" "$(printf '%s' "$rest" | cut -d' ' -f20)"
                SH, 'sh', $runtime->path, $prepared->containerWorkspaceFolder, $this->hostname(), (string) $preflight['port'], $logPath, (string) $ownership->launchClaim]);
        } catch (WorkspaceException $e) {
            // Usually a deadline, which ended the host's client and nothing
            // else. Whether the launch happened, or still will, is unknown.
            $this->cleanUpAfterFailedStart($prepared, $ownership, launchAnswered: false);

            throw $e;
        }

        if ($launched->failed()) {
            $this->cleanUpAfterFailedStart($prepared, $ownership, launchAnswered: false);

            throw OpenCodeException::serverStartFailed('the launch command did not complete inside the container');
        }

        $facts = $this->parse($launched->output);
        $outcome = (string) ($facts['launch'] ?? '');

        if ($outcome !== 'ok') {
            $this->cleanUpAfterFailedStart($prepared, $ownership, launchAnswered: $outcome !== '');

            throw OpenCodeException::serverStartFailed(match ($outcome) {
                'no_directory' => sprintf('the repository checkout [%s] is not a directory it could enter', $prepared->containerWorkspaceFolder),
                'no_claim' => sprintf('[%s] could not be created, and a launch that cannot be revoked is not made', $ownership->launchClaim),
                'no_log' => sprintf('its log [%s] could not be created, so its own output would be unreadable', $logPath),
                'died' => sprintf(
                    'the process exited immediately. Its output is at [%s] inside the container; it is not quoted '
                        .'here, and the ordinary causes are a bound port and an unreadable configuration',
                    $logPath,
                ),
                'unreadable' => 'the process started and its entry in "/proc" could not be read, so it could not be identified',
                default => 'the launch reported something else',
            });
        }

        $pid = (int) ($facts['pid'] ?? 0);
        $ticks = (string) ($facts['ticks'] ?? '');

        if ($pid < 1 || preg_match('/^\d+$/', $ticks) !== 1) {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverStartFailed('the launch did not report a usable process identity');
        }

        $ownership = $ownership->asRunning((string) $preflight['boot'], $pid, $ticks);

        // The second of the two writes: from here the record names a specific
        // process and the marker becomes a cross-check rather than the only
        // way back to it.
        $this->writeRecord($prepared, $ownership);

        return $this->verify($prepared, $ownership, $password, $logPath, $startedAt, $repositorySecrets);
    }

    /**
     * Establish that the intended process is running and its authenticated
     * endpoint answers.
     *
     * Two separate questions, asked in that order and never collapsed. The
     * process probe asks whether the thing at that PID is the thing that was
     * launched; the HTTP probe asks whether it is serving. Passing the second
     * without the first would accept any listener on that port, which inside a
     * container is not a theoretical concern — it is the repository's own
     * application.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function verify(
        PreparedWorkspace $prepared,
        ServerOwnership $ownership,
        string $password,
        string $logPath,
        int $startedAt,
        array $repositorySecrets,
    ): RunningServer {
        $identity = $this->identify($prepared, $ownership);

        if ($identity['state'] !== 'owned') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverIdentityMismatch($identity['because']);
        }

        // The handle the HTTP half of verification is made through, and the
        // handle this start returns. There is exactly one authenticated client
        // in the Factory now: the startup probe is an ordinary transport
        // request to "GET /api/info", not a second HTTP implementation living
        // in a shell heredoc beside the first.
        $connection = ServerConnection::to($ownership, (string) $ownership->version, $password, $repositorySecrets);

        $probe = $this->awaitEndpoint($prepared, $ownership, $connection);
        $readyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if ($probe['status'] !== 'ok') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw match ($probe['status']) {
                'unauthorised' => OpenCodeException::serverAuthenticationRejected(
                    'it rejected the password it was started with'
                ),
                'died' => OpenCodeException::serverNotReady('the process exited while the endpoint was being waited for'),
                'timeout' => OpenCodeException::serverNotReady(sprintf(
                    'it did not answer within %d seconds',
                    $this->startupTimeout(),
                )),
                'unreadable' => OpenCodeException::serverNotReady(
                    'the endpoint answered and what it answered could not be read as the information document'
                ),
                default => OpenCodeException::serverProbeUnavailable($probe['because']),
            };
        }

        $info = $probe['info'];
        $reportedPid = (int) ($info['pid'] ?? 0);

        if ($reportedPid !== $ownership->pid) {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverIdentityMismatch(sprintf(
                'the endpoint on port %d reports process %d and the Factory launched process %d',
                $ownership->port,
                $reportedPid,
                (int) $ownership->pid,
            ));
        }

        $version = (string) ($info['version'] ?? '');

        if ($version !== $ownership->version) {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::versionMismatch((string) $ownership->version, $version);
        }

        return new RunningServer(
            ownership: $ownership,
            connection: $connection,
            version: $version,
            hostname: (string) ($info['hostname'] ?? ''),
            reportedPid: $reportedPid,
            readyMs: $readyMs,
            logPath: $logPath,
            verified: [
                sprintf('it is running in container %s as %s', $ownership->shortContainerId(), $ownership->developmentUser),
                sprintf('process %d is [%s] and carries this invocation\'s launch marker', (int) $ownership->pid, $ownership->executable),
                sprintf('its start time %s rules out a recycled process id', (string) $ownership->startTicks),
                sprintf('it is bound to %s, which is container-local, and no host port was published', $this->hostname()),
                sprintf('its endpoint answered this invocation\'s own password in %d ms, over the same transport every '
                    .'later request uses', $readyMs),
                sprintf('the endpoint reports process %d and OpenCode %s, which are the ones launched', $reportedPid, $version),
                sprintf('its working directory is the repository checkout [%s]', $ownership->directory),
                'provider resolution was not asserted: this is a started server, not an engineering-ready one',
            ],
        );
    }

    /**
     * Wait for the authenticated endpoint to answer, through the transport.
     *
     * One route only. "GET /api/info" reports the version, the PID and the
     * hostname and discloses nothing — unlike "GET /api/model/default", which
     * the study found returns the resolved provider API key, and which nothing
     * in the Factory may call into a log.
     *
     * The loop lives here rather than in a shell script because the HTTP call
     * is now a transport call, and the two things a shell loop could do
     * cheaply that this has to do deliberately are both worth the cost: each
     * attempt that fails to reach the endpoint re-asks whether the process is
     * still there, so a server that exits during startup is reported as having
     * died rather than as having been slow, and an authentication refusal ends
     * the wait immediately instead of being retried until the deadline.
     *
     * @return array{status: string, because: string, info: array<string, mixed>}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function awaitEndpoint(
        PreparedWorkspace $prepared,
        ServerOwnership $ownership,
        ServerConnection $connection,
    ): array {
        $deadline = $this->startupTimeout();
        $startedAt = hrtime(true);
        $attempt = 0;

        while (true) {
            $attempt++;

            try {
                $response = $this->transport->request(
                    $prepared,
                    $connection,
                    'GET',
                    '/api/info',
                    timeout: max(5, (int) min($deadline, 15)),
                );
            } catch (OpenCodeException $e) {
                if ($e->type === 'transport_authentication_rejected') {
                    return ['status' => 'unauthorised', 'because' => $e->getMessage(), 'info' => []];
                }

                if ($e->type !== 'transport_unreachable' && $e->type !== 'transport_timed_out') {
                    return ['status' => 'unprobeable', 'because' => 'the probe did not run inside the container', 'info' => []];
                }

                // Unreachable is the ordinary state of a server that has not
                // finished binding. It is only interesting once the process
                // behind it is gone or the deadline has passed.
                $identity = $this->identify($prepared, $ownership);

                if ($identity['state'] === 'gone') {
                    return ['status' => 'died', 'because' => $identity['because'], 'info' => []];
                }

                if ($this->elapsedSeconds($startedAt) >= $deadline) {
                    return ['status' => 'timeout', 'because' => $e->getMessage(), 'info' => []];
                }

                sleep(1);

                continue;
            }

            if ($response->unauthorised()) {
                return ['status' => 'unauthorised', 'because' => $response->statusDescription(), 'info' => []];
            }

            if (! $response->successful) {
                if ($this->elapsedSeconds($startedAt) >= $deadline) {
                    return ['status' => 'timeout', 'because' => $response->statusDescription(), 'info' => []];
                }

                sleep(1);

                continue;
            }

            $info = $response->json();

            if ($info === null) {
                return ['status' => 'unreadable', 'because' => 'its body was not a JSON document', 'info' => []];
            }

            return ['status' => 'ok', 'because' => sprintf('it answered on attempt %d', $attempt), 'info' => $info];
        }
    }

    private function elapsedSeconds(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000_000);
    }

    /*
    |--------------------------------------------------------------------------
    | Inspecting
    |--------------------------------------------------------------------------
    */

    /**
     * What one workspace's server lifecycle is, verified, without changing it.
     *
     * Strictly read-only: it starts nothing, signals nothing, repairs nothing,
     * removes no record and reclaims nothing. This is how an interrupted
     * lifecycle is detected, and detection is as far as it goes — there is no
     * scanner, no scheduler and no automatic recovery anywhere in this
     * milestone.
     *
     * It never speaks HTTP. The password it would need was dropped when the
     * start that generated it returned, which is deliberate: process identity
     * is what a lifecycle acts on, and leaving a reusable credential behind so
     * that a status command could print a version number would be a poor
     * trade.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function inspect(PreparedWorkspace $prepared): ServerStatus
    {
        try {
            $this->containers->confirmPreparedContainer($prepared);

            $ownership = $this->readRecord($prepared);

            if ($ownership === null) {
                return new ServerStatus(
                    workspaceId: $prepared->workspaceId(),
                    state: ServerStatus::ABSENT,
                    findings: ['this workspace has no OpenCode server ownership record'],
                );
            }

            if (! hash_equals($ownership->containerId, $prepared->containerId)) {
                return new ServerStatus(
                    workspaceId: $prepared->workspaceId(),
                    state: ServerStatus::UNCERTAIN,
                    ownership: $ownership,
                    findings: [sprintf(
                        'the record names container %s and this environment is container %s, so nothing in it '
                            .'describes a process reachable from here',
                        $ownership->shortContainerId(),
                        $prepared->shortContainerId(),
                    )],
                );
            }

            return $ownership->identifiesProcess()
                ? $this->classifyRecordedProcess($prepared, $ownership)
                : $this->classifyInterruptedLaunch($prepared, $ownership);
        } catch (OpenCodeException $e) {
            throw $e
                ->during('server')
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * Classify a record that names a specific process.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function classifyRecordedProcess(PreparedWorkspace $prepared, ServerOwnership $ownership): ServerStatus
    {
        $identity = $this->identify($prepared, $ownership);

        if ($identity['state'] === 'owned') {
            $alive = $ownership->ownerAlive();

            return new ServerStatus(
                workspaceId: $prepared->workspaceId(),
                state: $alive === false ? ServerStatus::ORPHANED : ServerStatus::RUNNING,
                ownership: $ownership,
                findings: [
                    sprintf('process %d is the server this workspace recorded', (int) $ownership->pid),
                    $identity['because'],
                    match ($alive) {
                        true => sprintf('the Factory process %d that started it is still running', (int) $ownership->owner['pid']),
                        false => sprintf('the Factory process %d that started it is gone', (int) $ownership->owner['pid']),
                        default => 'whether the Factory process that started it is still running is not answerable from this host',
                    },
                    'nothing was reclaimed, restarted or signalled',
                ],
            );
        }

        if ($identity['state'] === 'gone') {
            // A recorded process that is gone is not a stopped server: a stop
            // the Factory performed would have removed this record. So the
            // lifecycle was interrupted, and that is reported rather than
            // tidied away.
            $sweep = $this->sweep($prepared, $ownership);

            return new ServerStatus(
                workspaceId: $prepared->workspaceId(),
                state: $sweep['state'] === 'swept' ? ServerStatus::INTERRUPTED : ServerStatus::UNCERTAIN,
                ownership: $ownership,
                findings: [
                    sprintf('the recorded process %d is gone: %s', (int) $ownership->pid, $identity['because']),
                    $sweep['because'],
                    'the record was retained: a shutdown the Factory performed removes it, so this one was interrupted',
                ],
                markedProcesses: $sweep['pids'],
            );
        }

        return new ServerStatus(
            workspaceId: $prepared->workspaceId(),
            state: ServerStatus::UNCERTAIN,
            ownership: $ownership,
            findings: [$identity['because'], 'an uncertain process is not an absent one'],
        );
    }

    /**
     * Classify a record written before a launch whose process identity never
     * arrived.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function classifyInterruptedLaunch(PreparedWorkspace $prepared, ServerOwnership $ownership): ServerStatus
    {
        $sweep = $this->sweep($prepared, $ownership);

        return new ServerStatus(
            workspaceId: $prepared->workspaceId(),
            state: $sweep['state'] === 'swept' ? ServerStatus::INTERRUPTED : ServerStatus::UNCERTAIN,
            ownership: $ownership,
            findings: [
                sprintf(
                    'a launch on port %d was recorded and its process identity never was, so the Factory was '
                        .'interrupted between the two',
                    $ownership->port,
                ),
                $sweep['because'],
                'looking does not establish that this launch is over: one that stalled may still be performed, and '
                    .'stopping it is what rules that out',
            ],
            markedProcesses: $sweep['pids'],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Stopping
    |--------------------------------------------------------------------------
    */

    /**
     * Terminate the specific owned server process inside the container.
     *
     * Bounded graceful termination first, forced termination of the *verified*
     * owned process if that is not enough, and a positive statement of
     * absence before anything is recorded as stopped. The ownership record is
     * removed last and only then — if termination cannot be confirmed it is
     * kept, which keeps the next start refused, because the alternative is a
     * running server that nothing knows about.
     *
     * Nothing else is touched: not the native session state, not the data
     * directory, not the configuration, not the executable and not the
     * container. The study established that sessions live in SQLite and that
     * a later server continues them, and that only holds if a stop leaves all
     * of it alone.
     *
     * Interrupting active engineering work and its descendant tool processes
     * is a different operation with different ordering requirements — the
     * study's conservative policy reconciles telemetry and interrupts
     * sessions, children first, before any process is signalled — and belongs
     * to the engineering invocation milestone.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function stop(PreparedWorkspace $prepared, ?ServerConnection $connection = null): ServerShutdown
    {
        try {
            $this->containers->confirmPreparedContainer($prepared);

            return WorkspaceLock::hold(
                dirname($this->recordPath($prepared)),
                fn () => OpenCodeException::serverBusy($prepared->workspaceId()),
                function () use ($prepared, $connection): ServerShutdown {
                    // "Whatever this workspace records" is not an operator's
                    // to stop while a strategy owns it. Whoever holds the
                    // connection started that server, and may always stop it.
                    if ($connection === null) {
                        WorkspaceOwnership::refuse($prepared);
                    }

                    $ownership = $this->readRecord($prepared);

                    if ($ownership === null) {
                        throw OpenCodeException::serverNotRunning($prepared->workspaceId());
                    }

                    if (! hash_equals($ownership->containerId, $prepared->containerId)) {
                        throw OpenCodeException::serverIdentityMismatch(sprintf(
                            'the record names container %s and this environment is container %s; nothing was '
                                .'signalled, because a PID means nothing outside the container it was recorded in',
                            $ownership->shortContainerId(),
                            $prepared->shortContainerId(),
                        ));
                    }

                    // A caller holding a connection is asserting *which*
                    // server it means, and that assertion is checked under the
                    // same lock the stop happens under. Without it, a handle
                    // left over from a server that has since been stopped and
                    // replaced would terminate its successor — the workspace
                    // is the same, the container is the same, and the record
                    // looks exactly as healthy as it did before. A caller that
                    // passes no connection is an operator saying "stop
                    // whatever this workspace records", which is a different
                    // and deliberate request.
                    if ($connection !== null) {
                        $mismatch = $connection->mismatch($ownership);

                        if ($mismatch !== null) {
                            throw OpenCodeException::staleConnection($mismatch);
                        }
                    }

                    return $ownership->identifiesProcess()
                        ? $this->stopRecordedProcess($prepared, $ownership)
                        : $this->stopInterruptedLaunch($prepared, $ownership);
                },
            );
        } catch (OpenCodeException $e) {
            throw $e
                ->during('server')
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function stopRecordedProcess(PreparedWorkspace $prepared, ServerOwnership $ownership): ServerShutdown
    {
        $startedAt = hrtime(true);
        $outcome = $this->terminate($prepared, $ownership, (int) $ownership->pid);

        if ($outcome['state'] === 'mismatch') {
            throw OpenCodeException::serverIdentityMismatch($outcome['because']);
        }

        if ($outcome['state'] === 'uncertain') {
            throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), $outcome['because']);
        }

        $sweep = $this->sweep($prepared, $ownership);

        if ($sweep['state'] !== 'swept') {
            throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), sprintf(
                'the recorded process is gone and the container could not then be swept for anything else carrying '
                    .'this lifecycle\'s marker: %s',
                $sweep['because'],
            ));
        }

        if ($sweep['pids'] !== []) {
            throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), sprintf(
                'the recorded process is gone and process(es) %s in the container still carry this lifecycle\'s '
                    .'launch marker',
                implode(', ', $sweep['pids']),
            ));
        }

        $elapsed = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        $this->removeRecord($prepared);

        return new ServerShutdown(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            pid: (int) $ownership->pid,
            signalled: $outcome['signalled'],
            terminatedGracefully: $outcome['signalled'] && ! $outcome['forced'],
            forced: $outcome['forced'],
            alreadyStopped: ! $outcome['signalled'],
            elapsedMs: $elapsed,
            verified: [
                $outcome['because'],
                'no process in the container carries this lifecycle\'s launch marker any more',
                'the native session state, the data directory, the configuration and the container were left as they were',
                'the ownership record was removed only after termination was established',
            ],
        );
    }

    /**
     * Resolve a launch whose process identity was never recorded.
     *
     * This is the one place the launch marker does the work the PID normally
     * does. Stopping an interrupted launch is not reclaiming it: nothing is
     * adopted, continued or restarted, and a process is only ever signalled
     * after satisfying the same identity requirements a recorded one does —
     * the pinned executable, the development user, and this lifecycle's own
     * marker. It is the only way out of an interrupted lifecycle short of
     * releasing the environment, and an operator has to ask for it.
     *
     * The launch itself is concluded first. Until it is, an empty container is
     * one the server has not appeared in yet.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function stopInterruptedLaunch(PreparedWorkspace $prepared, ServerOwnership $ownership): ServerShutdown
    {
        $startedAt = hrtime(true);
        $launch = $this->concludeLaunch($prepared, $ownership);

        if ($launch['state'] !== 'concluded') {
            throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), $launch['because']);
        }

        $sweep = $this->sweep($prepared, $ownership);

        if ($sweep['state'] !== 'swept') {
            throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), sprintf(
                'the record names no process and the container could not be swept for one carrying its marker: %s',
                $sweep['because'],
            ));
        }

        $signalled = false;
        $forced = false;
        $verified = [];

        foreach ($sweep['pids'] as $pid) {
            $outcome = $this->terminate($prepared, $ownership, $pid, requireTicks: false);

            if ($outcome['state'] !== 'terminated') {
                throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), sprintf(
                    'process %d carries this launch\'s marker and %s',
                    $pid,
                    $outcome['because'],
                ));
            }

            $signalled = $signalled || $outcome['signalled'];
            $forced = $forced || $outcome['forced'];
            $verified[] = sprintf('process %d carried this launch\'s marker and %s', $pid, $outcome['because']);
        }

        $after = $this->sweep($prepared, $ownership);

        if ($after['state'] !== 'swept' || $after['pids'] !== []) {
            throw OpenCodeException::serverTerminationUnconfirmed($prepared->workspaceId(), sprintf(
                'the container could not be confirmed clear of processes carrying this launch\'s marker: %s',
                $after['because'],
            ));
        }

        $this->removeRecord($prepared);

        return new ServerShutdown(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            pid: null,
            signalled: $signalled,
            terminatedGracefully: $signalled && ! $forced,
            forced: $forced,
            alreadyStopped: ! $signalled,
            elapsedMs: (int) round((hrtime(true) - $startedAt) / 1_000_000),
            verified: [
                sprintf('the interrupted launch on port %d was resolved from its own marker', $ownership->port),
                $launch['because'],
                ...($verified === [] ? ['no process in the container carried it, so the launch produced nothing that survived'] : $verified),
                'no process in the container carries this launch\'s marker any more',
                'nothing was adopted, continued or restarted',
            ],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Failure handling
    |--------------------------------------------------------------------------
    */

    /**
     * Bounded cleanup after an ordinary startup failure.
     *
     * A start that failed has to leave either nothing running or enough
     * information to deal with what is. So this terminates what it can
     * positively identify and removes the record only when the container is
     * confirmed clear; anything else keeps the record, which keeps the next
     * start refused and keeps the container, the PID and the start time
     * written down for a human.
     *
     * It raises its own failure rather than returning, because "the server
     * failed to start" and "the server failed to start and something may still
     * be running" are not the same report. The caller's own failure is
     * discarded in that case on purpose: the uncertain one is the one that
     * needs acting on.
     *
     * @param  bool  $launchAnswered  Whether the launch command was seen to finish. One that was not may yet run.
     *
     * @throws OpenCodeException
     */
    private function cleanUpAfterFailedStart(
        PreparedWorkspace $prepared,
        ServerOwnership $ownership,
        bool $launchAnswered = true,
    ): void {
        try {
            if (! $launchAnswered) {
                $launch = $this->concludeLaunch($prepared, $ownership);

                if ($launch['state'] !== 'concluded') {
                    throw OpenCodeException::serverCleanupUnconfirmed($prepared->workspaceId(), $launch['because']);
                }
            }

            if ($ownership->identifiesProcess()) {
                $outcome = $this->terminate($prepared, $ownership, (int) $ownership->pid);

                if ($outcome['state'] !== 'terminated') {
                    throw OpenCodeException::serverCleanupUnconfirmed($prepared->workspaceId(), $outcome['because']);
                }
            }

            $sweep = $this->sweep($prepared, $ownership);

            if ($sweep['state'] !== 'swept') {
                throw OpenCodeException::serverCleanupUnconfirmed($prepared->workspaceId(), $sweep['because']);
            }

            foreach ($sweep['pids'] as $pid) {
                $outcome = $this->terminate($prepared, $ownership, $pid, requireTicks: false);

                if ($outcome['state'] !== 'terminated') {
                    throw OpenCodeException::serverCleanupUnconfirmed($prepared->workspaceId(), sprintf(
                        'process %d carries this launch\'s marker and %s',
                        $pid,
                        $outcome['because'],
                    ));
                }
            }
        } catch (WorkspaceException $e) {
            throw OpenCodeException::serverCleanupUnconfirmed(
                $prepared->workspaceId(),
                'the container could not be reached to clean up after the failed start'
            );
        }

        $this->removeRecord($prepared);
    }

    /**
     * Hold a workspace whose failed start left its claim behind.
     *
     * The ownership record already refuses the next server. The hold refuses
     * the next invocation before it does anything at all, and is released by
     * a human rather than by whatever clears the record.
     */
    private function holdWhatIsStillClaimed(PreparedWorkspace $prepared, OpenCodeException|WorkspaceException $because): void
    {
        if (! $this->claimed($prepared)) {
            return;
        }

        try {
            $this->holds->place($prepared, new ExecutionHold(
                workspaceId: $prepared->workspaceId(),
                containerId: $prepared->containerId,
                reason: 'an OpenCode server was launched and it is not established that none is running or still to '
                    .'appear: '.$because->getMessage(),
                state: InterruptionOutcome::UNCERTAIN,
                placedAt: time(),
            ));
        } catch (OpenCodeException) {
            // The ownership record is still there and still refuses, and the
            // failure being reported is the one that matters.
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Container probes
    |--------------------------------------------------------------------------
    |
    | Each of these reads out of "/proc" rather than using pgrep, which plenty
    | of slim images do not have, and each reports how much of the process
    | table it actually read rather than only what it found there. That
    | distinction is the difference between "there is nothing" and "the probe
    | found nothing", and the second is never allowed to stand in for the
    | first.
    |
    */

    /**
     * Establish what the container can offer before anything is recorded: its
     * kernel boot identity, an HTTP client, a writable log location, and a
     * free container-local port.
     *
     * @return array{boot: string, port: int}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function preflight(PreparedWorkspace $prepared): array
    {
        $candidates = $this->portCandidates();

        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
            ports=$1; logdir=$2
            printf 'probe=ok\n'
            if [ -r /proc/sys/kernel/random/boot_id ]; then
                printf 'boot=%s\n' "$(cat /proc/sys/kernel/random/boot_id)"
            else
                printf 'boot=unknown\n'
            fi
            mkdir -p "$logdir" 2>/dev/null
            if [ -w "$logdir" ]; then printf 'logdir=yes\n'; else printf 'logdir=no\n'; fi
            listening=
            checked=no
            for f in /proc/net/tcp /proc/net/tcp6; do
                [ -r "$f" ] || continue
                checked=yes
                while read -r sl local rem st rest; do
                    [ "$sl" = "sl" ] && continue
                    [ "$st" = "0A" ] || continue
                    hex=${local##*:}
                    listening="$listening $(printf '%d' "0x$hex" 2>/dev/null)"
                done < "$f"
            done
            printf 'checked=%s\n' "$checked"
            free=
            for p in $ports; do
                busy=no
                for l in $listening; do [ "$l" = "$p" ] && busy=yes; done
                [ "$busy" = no ] && free="$free $p"
            done
            printf 'free=%s\n' "$(printf '%s' "$free" | tr -s ' ' ',' | sed 's/^,//')"
            SH, 'sh', implode(' ', $candidates), dirname($this->logPath())]);

        if ($result->failed()) {
            throw OpenCodeException::serverStartFailed('the container could not be examined before the launch');
        }

        $facts = $this->parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            throw OpenCodeException::serverStartFailed('the container did not answer the pre-launch check');
        }

        if (($facts['logdir'] ?? '') !== 'yes') {
            throw OpenCodeException::serverStartFailed(sprintf(
                'the server\'s log location [%s] is not writable by the development user',
                dirname($this->logPath()),
            ));
        }

        $boot = (string) ($facts['boot'] ?? 'unknown');

        // An unchecked port is used anyway — a launch onto a bound port fails
        // visibly and immediately — but a *checked* free port is preferred, so
        // the ordinary case never races the repository's own application.
        $free = array_values(array_filter(
            array_map(intval(...), explode(',', (string) ($facts['free'] ?? ''))),
            static fn (int $port): bool => $port > 0,
        ));

        if (($facts['checked'] ?? '') === 'yes' && $free === []) {
            throw OpenCodeException::serverStartFailed(sprintf(
                'none of the %d container-local ports offered from the configured range were free',
                count($candidates),
            ));
        }

        return [
            'boot' => preg_match('/^[0-9a-f-]{1,64}$/', $boot) === 1 ? $boot : 'unknown',
            'port' => $free === [] ? $candidates[0] : $free[0],
        ];
    }

    /**
     * Whether the process a record names is the process that was launched.
     *
     * @return array{state: string, because: string}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function identify(PreparedWorkspace $prepared, ServerOwnership $ownership): array
    {
        return $this->processes->identify(
            $prepared,
            (int) $ownership->pid,
            $ownership->startTicks,
            self::MARKER,
            $ownership->marker,
            $ownership->executable,
            $ownership->port,
            $ownership->developmentUser,
            $this->timeout(),
        );
    }

    /**
     * Establish that a launch nobody saw finish can no longer create a server.
     *
     * @return array{state: string, because: string}
     *
     * @throws WorkspaceException
     */
    private function concludeLaunch(PreparedWorkspace $prepared, ServerOwnership $ownership): array
    {
        return $this->processes->concludeLaunch(
            $prepared,
            $ownership->launchClaim,
            self::MARKER,
            $ownership->marker,
            $this->timeout(),
        );
    }

    /**
     * Every process in the container carrying one launch marker.
     *
     * @return array{state: string, because: string, pids: array<int, int>}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function sweep(PreparedWorkspace $prepared, ServerOwnership $ownership): array
    {
        return $this->processes->sweep(
            $prepared,
            self::MARKER,
            $ownership->marker,
            $ownership->executable,
            $this->timeout(),
        );
    }

    /**
     * Terminate one positively identified server process.
     *
     * @param  bool  $requireTicks  False only when resolving a launch whose start time was never recorded.
     * @return array{state: string, because: string, signalled: bool, forced: bool}
     *
     * @throws WorkspaceException
     */
    private function terminate(
        PreparedWorkspace $prepared,
        ServerOwnership $ownership,
        int $pid,
        bool $requireTicks = true,
    ): array {
        return $this->processes->terminate(
            $prepared,
            $pid,
            $requireTicks ? $ownership->startTicks : null,
            self::MARKER,
            $ownership->marker,
            $ownership->executable,
            $this->shutdownTimeout(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The workspace's own ownership record
    |--------------------------------------------------------------------------
    */

    /** Where one workspace's server ownership record lives. */
    public function recordPath(PreparedWorkspace $prepared): string
    {
        return $prepared->workspace->path.DIRECTORY_SEPARATOR.self::DIRECTORY.DIRECTORY_SEPARATOR.self::RECORD;
    }

    /** Whether this workspace still claims a server, in whatever state. Nothing confirmed stopped leaves a claim. */
    public function claimed(PreparedWorkspace $prepared): bool
    {
        return is_file($this->recordPath($prepared));
    }

    /**
     * Refuse to start over any existing claim, whatever state it is in.
     *
     * Every non-absent state refuses, which is the point: a running server
     * refuses because only one is allowed, and an interrupted, orphaned or
     * uncertain one refuses because the Factory cannot say what is running,
     * and starting a second server over a live one is the failure this whole
     * component exists to prevent.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function refuseExistingClaim(PreparedWorkspace $prepared): void
    {
        $ownership = $this->readRecord($prepared);

        if ($ownership === null) {
            return;
        }

        $status = ! hash_equals($ownership->containerId, $prepared->containerId)
            ? new ServerStatus($prepared->workspaceId(), ServerStatus::UNCERTAIN, $ownership)
            : ($ownership->identifiesProcess()
                ? $this->classifyRecordedProcess($prepared, $ownership)
                : $this->classifyInterruptedLaunch($prepared, $ownership));

        throw match ($status->state) {
            ServerStatus::RUNNING => OpenCodeException::serverAlreadyRunning(
                $prepared->workspaceId(),
                (string) $status->refusal(),
            ),
            ServerStatus::ORPHANED => OpenCodeException::orphanedServer(
                $prepared->workspaceId(),
                (string) $status->refusal(),
            ),
            default => OpenCodeException::serverOwnershipUnresolved(
                $prepared->workspaceId(),
                (string) ($status->refusal() ?? 'its state could not be established'),
            ),
        };
    }

    /**
     * The recorded claim, or null when there is none.
     *
     * @throws OpenCodeException
     */
    private function readRecord(PreparedWorkspace $prepared): ?ServerOwnership
    {
        $path = $this->recordPath($prepared);

        if (! is_file($path)) {
            return null;
        }

        $record = json_decode((string) @file_get_contents($path), true);

        if (! is_array($record)) {
            throw OpenCodeException::serverRecordNotReadable('it is not readable as JSON');
        }

        return ServerOwnership::fromArray($record, $prepared->workspaceId());
    }

    /** @throws OpenCodeException */
    private function writeRecord(PreparedWorkspace $prepared, ServerOwnership $ownership): void
    {
        $path = $this->recordPath($prepared);
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::serverRecordNotWritable(sprintf('[%s] could not be created', $directory));
        }

        $staged = $path.'.incoming';
        $contents = (string) json_encode($ownership->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($staged, $contents) === false || ! @rename($staged, $path)) {
            @unlink($staged);

            throw OpenCodeException::serverRecordNotWritable(sprintf('[%s] could not be written', $path));
        }

        @chmod($path, 0o600);
    }

    /** @throws OpenCodeException */
    private function removeRecord(PreparedWorkspace $prepared): void
    {
        $path = $this->recordPath($prepared);

        if (is_file($path) && ! @unlink($path)) {
            throw OpenCodeException::serverRecordNotWritable(sprintf(
                '[%s] could not be removed. The server was terminated and the record still claims it, which will '
                    .'refuse the next start until it is removed by hand.',
                $path,
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Paths and settings
    |--------------------------------------------------------------------------
    */

    /** The loopback interface the server binds inside the container. */
    public function hostname(): string
    {
        return (string) config('factory.opencode.server.hostname');
    }

    /** Where the server's own output goes inside the container. */
    public function logPath(): string
    {
        return $this->configuration->stateDirectories()['state'].'/'.self::LOG;
    }

    /**
     * Ports offered to the container's free-port check, drawn at random from
     * the configured range.
     *
     * @return array<int, int>
     *
     * @throws OpenCodeException
     */
    private function portCandidates(): array
    {
        /** @var array<int, int> $range */
        $range = (array) config('factory.opencode.server.port_range');
        $low = (int) ($range[0] ?? 0);
        $high = (int) ($range[1] ?? 0);

        if ($low < 1024 || $high > 65535 || $high - $low < self::PORT_CANDIDATES) {
            throw OpenCodeException::serverStartFailed(
                'the configured container-local port range is not a usable range of unprivileged ports'
            );
        }

        $candidates = [];

        while (count($candidates) < self::PORT_CANDIDATES) {
            $candidates[random_int($low, $high)] = true;
        }

        return array_keys($candidates);
    }

    private function startupTimeout(): int
    {
        return max(1, (int) config('factory.opencode.server.startup_timeout'));
    }

    private function shutdownTimeout(): int
    {
        return max(1, (int) config('factory.opencode.server.shutdown_timeout'));
    }

    private function timeout(): int
    {
        return max(1, (int) config('factory.opencode.server.command_timeout'));
    }

    /*
    |--------------------------------------------------------------------------
    | Plumbing
    |--------------------------------------------------------------------------
    */

    /**
     * One container command with the full invocation environment, the launch
     * marker included.
     *
     * The marker is a setting rather than a secret: it is delivered inline, it
     * appears in the host process table, and that is correct for a random
     * identifier whose entire job is to be findable.
     *
     * @param  array<int, string>  $command
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function execute(
        PreparedWorkspace $prepared,
        InvocationEnvironment $environment,
        string $marker,
        array $command,
        ?int $timeout = null,
    ): CommandResult {
        return $this->configuration->executeWithEnvironment(
            $prepared,
            $command,
            $environment,
            $timeout ?? $this->timeout(),
            settings: [self::MARKER => $marker],
        );
    }

    /**
     * One process probe, with no engineering environment at all.
     *
     * Reading a process table needs no credential, no server password and no
     * runtime settings, so none is delivered: a diagnostic command that
     * carries secrets is a diagnostic command that can leak them.
     *
     * @param  array<int, string>  $command
     *
     * @throws WorkspaceException
     */
    private function asDevelopmentUser(PreparedWorkspace $prepared, array $command, ?int $timeout = null): CommandResult
    {
        return $this->containers->executeAsDevelopmentUser(
            $prepared,
            $command,
            timeout: $timeout ?? $this->timeout(),
        );
    }

    /**
     * "key=value" lines from a probe, as a map.
     *
     * @return array<string, string>
     */
    private function parse(string $output): array
    {
        return ContainerProcesses::parse($output);
    }
}
