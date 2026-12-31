<?php

namespace App\OpenCode;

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
 * contains. There is no HTTP client, no transport, no connection pool, no
 * session API, no event stream, no supervisor, no health-check scheduler, no
 * restart policy, no reconciliation job and no database table. The one HTTP
 * request this file makes is "GET /api/info", because without it a started
 * *process* cannot be distinguished from a started *server*, and that is the
 * narrowest question whose answer the lifecycle actually needs. General API
 * transport is the next milestone's, provider readiness the one after that.
 *
 * Six rules shape the implementation, and each of them is a thing the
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
 * - **Nothing is reclaimed.** An orphan is reported for a human decision. The
 *   study showed that killing the host-side Docker client does not stop the
 *   in-container process, so an orphan may be a server with live engineering
 *   work attached, and adopting one automatically would attach that work to a
 *   process that never started it.
 * - **The password never lands anywhere.** It is generated per invocation,
 *   delivered to the process by name through the Docker client's own
 *   environment, handed to the verification probe the same way, and dropped.
 *   It is in no argument list, no ownership record, no log and no returned
 *   object — which also means a started server cannot be re-probed over HTTP
 *   later, and that is a property, not a gap.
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

    /** How many ports are offered to the container's free-port check at once. */
    private const PORT_CANDIDATES = 8;

    /**
     * What stands in for a start time that was never recorded.
     *
     * A word rather than an empty string: a development command is an argument
     * array of non-empty arguments, and an empty one is refused before it
     * reaches Docker.
     */
    private const NO_START_TIME = 'none';

    public function __construct(
        private readonly OpenCodeInstallation $installation,
        private readonly OpenCodeConfiguration $configuration,
        private readonly DevContainers $containers,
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
     * The order is load-bearing. Credentials are resolved on the host before
     * any container is touched, so a missing engineering key fails before a
     * process exists. Workspace identity, the installed runtime and the
     * installed configuration are each verified before the lock is taken.
     * Inside the lock, an existing claim refuses the start, a stray runtime
     * refuses the start, and only then is a password generated.
     *
     * @param  array<int, string>|null  $providers  An explicit administrator-approved provider set.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function start(
        PreparedWorkspace $prepared,
        ?string $agent = null,
        ?array $providers = null,
    ): RunningServer {
        // Host-side and first: an invocation whose credentials cannot be
        // assembled must fail before anything in a container changes.
        $environment = $this->configuration->environmentFor($agent, $providers);
        $version = null;

        try {
            $this->containers->confirmPreparedContainer($prepared);

            // Before anything that asserts no OpenCode is running. Runtime
            // verification refuses *any* running OpenCode process, by design
            // and for good reason — so asking it first would describe this
            // workspace's own recorded server as somebody else's stray
            // daemon, and tell an operator to go and find something that is
            // written down two directories away. The claim is read first so a
            // second start is refused as what it is.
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

            return WorkspaceLock::hold(
                dirname($this->recordPath($prepared)),
                fn () => OpenCodeException::serverBusy($prepared->workspaceId()),
                function () use ($prepared, $runtime, $configured, $environment): RunningServer {
                    // Read again under the lock: the first read was before it,
                    // and a claim that appeared in between is the race this
                    // exists to lose safely.
                    $this->refuseExistingClaim($prepared);

                    // No OpenCode process at all may be running: an unrecorded
                    // one is not the Factory's to own, and a second server on
                    // the same native data directory merges both workspaces'
                    // sessions under one project.
                    $this->installation->confirmNoRuntimeRunning($prepared);

                    return $this->launch($prepared, $runtime, $configured, $environment);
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
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function launch(
        PreparedWorkspace $prepared,
        InstalledRuntime $runtime,
        RuntimeConfiguration $configured,
        InvocationEnvironment $environment,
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
        );

        // Written before the launch, and this is the whole reason the marker
        // exists: from here on, an interruption leaves behind enough to find
        // and identify whatever the next line started.
        $this->writeRecord($prepared, $ownership);

        $password = bin2hex(random_bytes(32));
        $launching = $environment->withServerPassword($password);

        $startedAt = hrtime(true);

        $launched = $this->execute($prepared, $launching, $marker, ['sh', '-c', <<<'SH'
            bin=$1; dir=$2; host=$3; port=$4; log=$5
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
            SH, 'sh', $runtime->path, $prepared->containerWorkspaceFolder, $this->hostname(), (string) $preflight['port'], $logPath]);

        if ($launched->failed()) {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverStartFailed('the launch command did not complete inside the container');
        }

        $facts = $this->parse($launched->output);
        $outcome = (string) ($facts['launch'] ?? '');

        if ($outcome !== 'ok') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverStartFailed(match ($outcome) {
                'no_directory' => sprintf('the repository checkout [%s] is not a directory it could enter', $prepared->containerWorkspaceFolder),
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

        return $this->verify($prepared, $ownership, $launching, $logPath, $startedAt);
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
        InvocationEnvironment $environment,
        string $logPath,
        int $startedAt,
    ): RunningServer {
        $identity = $this->identify($prepared, $ownership);

        if ($identity['state'] !== 'owned') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverIdentityMismatch($identity['because']);
        }

        $probe = $this->probe($prepared, $ownership, $environment, $this->startupTimeout());
        $readyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if ($probe['status'] === 'unauthorised') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverAuthenticationRejected(
                'it answered 401 to the password it was started with'
            );
        }

        if ($probe['status'] === 'unprobeable') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverProbeUnavailable('the probe did not run inside the container');
        }

        if ($probe['status'] !== 'ok') {
            $this->cleanUpAfterFailedStart($prepared, $ownership);

            throw OpenCodeException::serverNotReady(match ($probe['status']) {
                'died' => 'the process exited while the endpoint was being waited for',
                'timeout' => sprintf('it did not answer within %d seconds', $this->startupTimeout()),
                'unreachable' => 'the probe could not reach the endpoint, and what it answered could not be read',
                default => 'the probe reported something else',
            });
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
                sprintf('its endpoint answered 200 to this invocation\'s own password in %d ms', $readyMs),
                sprintf('the endpoint reports process %d and OpenCode %s, which are the ones launched', $reportedPid, $version),
                sprintf('its working directory is the repository checkout [%s]', $ownership->directory),
                'provider resolution was not asserted: this is a started server, not an engineering-ready one',
            ],
        );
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
    public function stop(PreparedWorkspace $prepared): ServerShutdown
    {
        try {
            $this->containers->confirmPreparedContainer($prepared);

            return WorkspaceLock::hold(
                dirname($this->recordPath($prepared)),
                fn () => OpenCodeException::serverBusy($prepared->workspaceId()),
                function () use ($prepared): ServerShutdown {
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
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function stopInterruptedLaunch(PreparedWorkspace $prepared, ServerOwnership $ownership): ServerShutdown
    {
        $startedAt = hrtime(true);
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
     * @throws OpenCodeException
     */
    private function cleanUpAfterFailedStart(PreparedWorkspace $prepared, ServerOwnership $ownership): void
    {
        try {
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
            if command -v curl >/dev/null 2>&1; then printf 'client=curl\n'; else printf 'client=native\n'; fi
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
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', self::IDENTITY_PROBE, 'sh',
            (string) $ownership->pid,
            $ownership->startTicks ?? self::NO_START_TIME,
            $ownership->marker,
            (string) $ownership->port,
            $ownership->executable,
            self::MARKER,
        ]);

        if ($result->failed()) {
            return ['state' => 'unknown', 'because' => 'the process probe did not complete inside the container'];
        }

        $facts = $this->parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            return ['state' => 'unknown', 'because' => 'the container has no readable process table'];
        }

        return match ((string) ($facts['alive'] ?? '')) {
            'no' => ['state' => 'gone', 'because' => sprintf('there is no process %d in the container', (int) $ownership->pid)],
            'zombie' => ['state' => 'gone', 'because' => sprintf('process %d has terminated and not yet been reaped', (int) $ownership->pid)],
            'recycled' => ['state' => 'gone', 'because' => sprintf(
                'process %d started at a different time from the one recorded, so the recorded process is gone and '
                    .'its id has been reused',
                (int) $ownership->pid,
            )],
            'yes' => $this->matchIdentity($facts, $ownership),
            default => ['state' => 'unknown', 'because' => sprintf(
                'what is at process %d in the container could not be established',
                (int) $ownership->pid,
            )],
        };
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{state: string, because: string}
     */
    private function matchIdentity(array $facts, ServerOwnership $ownership): array
    {
        if (($facts['argv0'] ?? '') !== $ownership->executable) {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d is not the pinned executable [%s]',
                (int) $ownership->pid,
                $ownership->executable,
            )];
        }

        if (($facts['uid'] ?? '') === '' || ($facts['uid'] ?? '') !== ($facts['me'] ?? "\0")) {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d does not run as the development user [%s]',
                (int) $ownership->pid,
                $ownership->developmentUser,
            )];
        }

        if (($facts['port'] ?? '') !== 'yes') {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d was not invoked with the recorded port %d',
                (int) $ownership->pid,
                $ownership->port,
            )];
        }

        if (($facts['marker'] ?? '') === 'unknown') {
            return ['state' => 'unknown', 'because' => sprintf(
                'the environment of process %d could not be read, so its launch marker could not be checked',
                (int) $ownership->pid,
            )];
        }

        if (($facts['marker'] ?? '') !== 'yes') {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d does not carry this lifecycle\'s launch marker',
                (int) $ownership->pid,
            )];
        }

        return ['state' => 'owned', 'because' => sprintf(
            'process %d is [%s], runs as the development user, was invoked with port %d, carries this lifecycle\'s '
                .'launch marker and started at the recorded time',
            (int) $ownership->pid,
            $ownership->executable,
            $ownership->port,
        )];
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
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', self::SWEEP_PROBE, 'sh',
            $ownership->marker,
            $ownership->executable,
            self::MARKER,
        ]);

        $unknown = static fn (string $because): array => ['state' => 'unknown', 'because' => $because, 'pids' => []];

        if ($result->failed()) {
            return $unknown('the marker sweep did not complete inside the container');
        }

        $facts = $this->parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            return $unknown('the container has no readable process table');
        }

        if (($facts['self'] ?? '') !== 'yes') {
            return $unknown(
                'the sweep did not find its own process in the table it enumerated, so what it enumerated is not this '
                    .'container\'s processes'
            );
        }

        if (($facts['hidden'] ?? '') !== 'no') {
            return $unknown(
                '"/proc" in this container does not list other users\' processes, so a server started by another user '
                    .'would not appear in the sweep at all'
            );
        }

        if (preg_match('/^\d+$/', (string) ($facts['unreadable'] ?? '')) !== 1
            || preg_match('/^\d+$/', (string) ($facts['seen'] ?? '')) !== 1) {
            return $unknown('the sweep did not report how much of the process table it read');
        }

        if ((int) $facts['unreadable'] > 0) {
            return $unknown(sprintf(
                '%d of the %d process entries in the container could not be read, and an unreadable entry is not an '
                    .'absent server',
                (int) $facts['unreadable'],
                (int) $facts['seen'],
            ));
        }

        $pids = array_values(array_filter(
            array_map(intval(...), explode(',', (string) ($facts['pids'] ?? ''))),
            static fn (int $pid): bool => $pid > 0,
        ));

        return [
            'state' => 'swept',
            'because' => $pids === []
                ? sprintf('all %d process entries in the container were read and none carries this launch marker', (int) $facts['seen'])
                : sprintf('process(es) %s in the container carry this launch marker', implode(', ', $pids)),
            'pids' => $pids,
        ];
    }

    /**
     * The minimum HTTP probe a lifecycle needs: does the authenticated local
     * endpoint answer, and is it the process that was launched?
     *
     * Deliberately one route. "GET /api/info" reports the version, the PID and
     * the hostname and discloses nothing — unlike "GET /api/model/default",
     * which the study found returns the resolved provider API key, and which
     * nothing in the Factory may call into a log.
     *
     * The password reaches the client without ever being an argument: curl
     * reads it from a configuration document on standard input, and the
     * fallback reads it from its own environment. It reaches the container the
     * way every other secret does: named, never written, taken from the Docker
     * client's own environment.
     *
     * Two clients, because one of them is not always there. Of four real
     * Factory-prepared containers on the development host, exactly one shipped
     * curl, and the Development Environment Contract does not require it — the
     * repository owns its image, and refusing three images out of four for
     * want of an HTTP client would be the Factory imposing a dependency it has
     * no business imposing. So curl is preferred, and the pinned OpenCode
     * executable itself is the fallback: it is present by construction,
     * authenticates from its environment, and was measured leaving no extra
     * process behind. It is always addressed with "--server", which is what
     * keeps a CLI invocation from registering the background service that is
     * its documented default.
     *
     * The fallback's one weakness is stated rather than hidden: it reports
     * authentication failure in prose, so that one case is recognised by
     * matching its message. The executable is pinned to an exact version, so
     * the message is pinned with it, but it is still the only place in this
     * component that reads what a subprocess said rather than how it exited.
     *
     * @return array{status: string, info: array<string, mixed>}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function probe(
        PreparedWorkspace $prepared,
        ServerOwnership $ownership,
        InvocationEnvironment $environment,
        int $deadline,
    ): array {
        $result = $this->execute($prepared, $environment, $ownership->marker, ['sh', '-c', self::HTTP_PROBE, 'sh',
            $ownership->hostname,
            (string) $ownership->port,
            (string) $deadline,
            (string) $ownership->pid,
            $ownership->executable,
        ], timeout: $deadline + 30);

        if ($result->failed()) {
            return ['status' => 'unreachable', 'info' => []];
        }

        $facts = $this->parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            // Reported rather than raised: a start that cannot be verified is
            // still a start that has to be cleaned up, and raising from here
            // would walk past that.
            return ['status' => 'unprobeable', 'info' => []];
        }

        $status = (string) ($facts['status'] ?? '');

        if ($status !== 'ok') {
            return ['status' => $status === '' ? 'unreachable' : $status, 'info' => []];
        }

        $info = json_decode((string) ($facts['body'] ?? ''), true);

        if (! is_array($info)) {
            return ['status' => 'unreachable', 'info' => []];
        }

        return ['status' => 'ok', 'info' => $info];
    }

    /**
     * Terminate one positively identified process, and establish that it is
     * gone.
     *
     * Identity is re-checked inside the container immediately before the
     * signal, in the same command, because anything checked in a previous
     * command is a check against a process that may since have exited and had
     * its id reused. A process that fails any identity requirement is reported
     * and never signalled.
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
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', self::TERMINATION, 'sh',
            (string) $pid,
            $requireTicks ? (string) $ownership->startTicks : self::NO_START_TIME,
            $ownership->marker,
            $ownership->executable,
            (string) $this->shutdownTimeout(),
            self::MARKER,
        ], timeout: $this->shutdownTimeout() + 60);

        $uncertain = static fn (string $because): array => [
            'state' => 'uncertain', 'because' => $because, 'signalled' => false, 'forced' => false,
        ];

        if ($result->failed()) {
            return $uncertain('the termination command did not complete inside the container');
        }

        $facts = $this->parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            return $uncertain('the container has no readable process table, so termination could not be established');
        }

        $signalled = ($facts['signalled'] ?? '') === 'yes';
        $forced = ($facts['forced'] ?? '') === 'yes';

        return match ((string) ($facts['outcome'] ?? '')) {
            'already_gone' => [
                'state' => 'terminated',
                'because' => sprintf('process %d was already gone, and nothing was signalled', $pid),
                'signalled' => false,
                'forced' => false,
            ],
            'recycled' => [
                'state' => 'terminated',
                'because' => sprintf(
                    'process %d started at a different time from the one recorded, so the owned process had already '
                        .'gone and its id had been reused; nothing was signalled',
                    $pid,
                ),
                'signalled' => false,
                'forced' => false,
            ],
            'zombie' => [
                'state' => 'terminated',
                'because' => sprintf('process %d had terminated and not yet been reaped; nothing was signalled', $pid),
                'signalled' => false,
                'forced' => false,
            ],
            'terminated' => [
                'state' => 'terminated',
                'because' => $forced
                    ? sprintf('process %d did not stop within %d seconds of SIGTERM and was terminated with SIGKILL, which was confirmed', $pid, $this->shutdownTimeout())
                    : sprintf('process %d stopped on SIGTERM, which was confirmed inside the container', $pid),
                'signalled' => true,
                'forced' => $forced,
            ],
            'alive' => [
                'state' => 'uncertain',
                'because' => sprintf(
                    'process %d is still there after SIGTERM and SIGKILL, so its termination cannot be stated',
                    $pid,
                ),
                'signalled' => $signalled,
                'forced' => $forced,
            ],
            'mismatch' => [
                'state' => 'mismatch',
                'because' => sprintf('process %d is not the pinned executable [%s]; nothing was signalled', $pid, $ownership->executable),
                'signalled' => false,
                'forced' => false,
            ],
            'foreign' => [
                'state' => 'mismatch',
                'because' => sprintf('process %d does not run as the development user; nothing was signalled', $pid),
                'signalled' => false,
                'forced' => false,
            ],
            'unmarked' => [
                'state' => 'mismatch',
                'because' => sprintf(
                    'process %d does not carry this lifecycle\'s launch marker; nothing was signalled, because an '
                        .'unidentified process is not a server',
                    $pid,
                ),
                'signalled' => false,
                'forced' => false,
            ],
            'unreadable' => $uncertain(sprintf(
                'process %d could not be read well enough to identify it, so nothing was signalled and its state is '
                    .'not established',
                $pid,
            )),
            default => $uncertain(sprintf('the termination probe reported something else about process %d', $pid)),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | The container probes themselves
    |--------------------------------------------------------------------------
    |
    | POSIX shell, no pgrep, no awk, no bashisms. Each reports "key=value"
    | lines and nothing else, and none of them ever prints the contents of a
    | process environment — only whether it contains one known marker. The
    | start time of a process is read out of "/proc/<pid>/stat" field 22, taken
    | from after the *last* ") " in the line, because a process's own name sits
    | in parentheses in field 2 and may contain anything, including that.
    |
    */

    private const IDENTITY_PROBE = <<<'SH'
        pid=$1; want=$2; marker=$3; port=$4; bin=$5; var=$6
        [ -d /proc/1 ] || { printf 'probe=unavailable\n'; exit 0; }
        printf 'probe=ok\n'
        printf 'me=%s\n' "$(id -u)"
        if [ ! -d "/proc/$pid" ]; then printf 'alive=no\n'; exit 0; fi
        line=$(cat "/proc/$pid/stat" 2>/dev/null) || { printf 'alive=unknown\n'; exit 0; }
        rest=${line##*') '}
        if [ "$(printf '%s' "$rest" | cut -d' ' -f1)" = Z ]; then printf 'alive=zombie\n'; exit 0; fi
        ticks=$(printf '%s' "$rest" | cut -d' ' -f20)
        if [ "$want" != none ] && [ "$ticks" != "$want" ]; then printf 'alive=recycled\n'; exit 0; fi
        printf 'alive=yes\nticks=%s\n' "$ticks"
        printf 'argv0=%s\n' "$(head -c 4096 "/proc/$pid/cmdline" 2>/dev/null | tr '\0' '\n' | head -n 1)"
        printf 'uid=%s\n' "$(grep '^Uid:' "/proc/$pid/status" 2>/dev/null | head -n 1 | tr -s '\011 ' ' ' | cut -d' ' -f2)"
        if head -c 4096 "/proc/$pid/cmdline" 2>/dev/null | tr '\0' '\n' | grep -qx -- "$port"; then
            printf 'port=yes\n'
        else
            printf 'port=no\n'
        fi
        if [ ! -r "/proc/$pid/environ" ]; then printf 'marker=unknown\n'; exit 0; fi
        if tr '\0' '\n' < "/proc/$pid/environ" 2>/dev/null | grep -qx -- "$var=$marker"; then
            printf 'marker=yes\n'
        else
            printf 'marker=no\n'
        fi
        SH;

    private const SWEEP_PROBE = <<<'SH'
        marker=$1; bin=$2; var=$3
        [ -d /proc/1 ] || { printf 'probe=unavailable\n'; exit 0; }
        hidden=unknown
        if [ -r /proc/self/mounts ]; then
            hidden=no
            while read -r source target fstype options rest; do
                [ "$target" = /proc ] && [ "$fstype" = proc ] || continue
                case ",$options," in
                    *,hidepid=0,*|*,hidepid=off,*) ;;
                    *,hidepid=*) hidden=yes ;;
                esac
            done < /proc/self/mounts
        fi
        seen=0
        unreadable=0
        self=no
        pids=
        for d in /proc/[0-9]*; do
            # A directory that is gone is a process that exited between the
            # listing and the read, which is ordinary and says nothing.
            [ -d "$d" ] || continue
            seen=$((seen + 1))
            [ "$d" = "/proc/$$" ] && self=yes
            if [ ! -r "$d/cmdline" ]; then unreadable=$((unreadable + 1)); continue; fi
            argv0=$(head -c 4096 "$d/cmdline" 2>/dev/null | tr '\0' '\n' | head -n 1)
            [ "$argv0" = "$bin" ] || continue
            if [ ! -r "$d/environ" ]; then unreadable=$((unreadable + 1)); continue; fi
            if tr '\0' '\n' < "$d/environ" 2>/dev/null | grep -qx -- "$var=$marker"; then
                pids="$pids,${d#/proc/}"
            fi
        done
        printf 'probe=ok\nhidden=%s\nseen=%s\nunreadable=%s\nself=%s\npids=%s\n' \
            "$hidden" "$seen" "$unreadable" "$self" "${pids#,}"
        SH;

    private const HTTP_PROBE = <<<'SH'
        host=$1; port=$2; deadline=$3; pid=$4; bin=$5
        [ -d /proc/1 ] || { printf 'probe=unavailable\n'; exit 0; }
        if command -v curl >/dev/null 2>&1; then client=curl; else client=native; fi
        printf 'probe=ok\nclient=%s\n' "$client"
        waited=0
        while :; do
            if [ ! -d "/proc/$pid" ]; then printf 'status=died\n'; exit 0; fi
            if [ "$client" = curl ]; then
                # The password is written to curl's own configuration document
                # on standard input, so it is in no argument list in here
                # either.
                out=$(printf 'user = "opencode:%s"\n' "$OPENCODE_SERVER_PASSWORD" \
                    | curl -s -m 5 -K - -w '\n%{http_code}' "http://$host:$port/api/info" 2>/dev/null)
                code=$(printf '%s' "$out" | tail -n 1)
                body=$(printf '%s' "$out" | sed '$d')
            else
                # The pinned executable, addressed to this server with
                # "--server" so that it can never register a background
                # service, and authenticating from its environment so the
                # password is in no argument list here either.
                body=$("$bin" api --server "http://$host:$port" GET /api/info 2>&1)
                case "$body" in
                    \{*) code=200 ;;
                    *'rejected the password'*) code=401 ;;
                    *) code=000 ;;
                esac
            fi
            case "$code" in
                200)
                    printf 'status=ok\ncode=200\n'
                    printf 'body=%s\n' "$(printf '%s' "$body" | head -c 4096 | tr -d '\n')"
                    exit 0
                    ;;
                401|403)
                    printf 'status=unauthorised\ncode=%s\n' "$code"
                    exit 0
                    ;;
            esac
            if [ "$waited" -ge "$deadline" ]; then printf 'status=timeout\ncode=%s\n' "$code"; exit 0; fi
            sleep 1
            waited=$((waited + 1))
        done
        SH;

    private const TERMINATION = <<<'SH'
        pid=$1; want=$2; marker=$3; bin=$4; grace=$5; var=$6
        [ -d /proc/1 ] || { printf 'probe=unavailable\n'; exit 0; }
        printf 'probe=ok\n'

        state_of() {
            line=$(cat "/proc/$1/stat" 2>/dev/null) || return 1
            rest=${line##*') '}
            s=$(printf '%s' "$rest" | cut -d' ' -f1)
            t=$(printf '%s' "$rest" | cut -d' ' -f20)
            return 0
        }

        # Identity, re-established here and not inherited from an earlier
        # command: a check made against a process that has since exited and had
        # its id reused is worse than no check at all.
        if [ ! -d "/proc/$pid" ]; then printf 'outcome=already_gone\nsignalled=no\n'; exit 0; fi
        state_of "$pid" || { printf 'outcome=unreadable\nsignalled=no\n'; exit 0; }
        [ "$s" = Z ] && { printf 'outcome=zombie\nsignalled=no\n'; exit 0; }
        if [ "$want" != none ] && [ "$t" != "$want" ]; then printf 'outcome=recycled\nsignalled=no\n'; exit 0; fi
        argv0=$(head -c 4096 "/proc/$pid/cmdline" 2>/dev/null | tr '\0' '\n' | head -n 1)
        [ "$argv0" = "$bin" ] || { printf 'outcome=mismatch\nsignalled=no\n'; exit 0; }
        uid=$(grep '^Uid:' "/proc/$pid/status" 2>/dev/null | head -n 1 | tr -s '\011 ' ' ' | cut -d' ' -f2)
        [ -n "$uid" ] && [ "$uid" = "$(id -u)" ] || { printf 'outcome=foreign\nsignalled=no\n'; exit 0; }
        [ -r "/proc/$pid/environ" ] || { printf 'outcome=unreadable\nsignalled=no\n'; exit 0; }
        tr '\0' '\n' < "/proc/$pid/environ" 2>/dev/null | grep -qx -- "$var=$marker" \
            || { printf 'outcome=unmarked\nsignalled=no\n'; exit 0; }
        want=$t

        gone=no
        forced=no
        kill -TERM "$pid" 2>/dev/null
        i=0
        while [ "$i" -lt "$grace" ]; do
            if [ ! -d "/proc/$pid" ]; then gone=yes; break; fi
            if state_of "$pid"; then
                [ "$s" = Z ] && { gone=yes; break; }
                [ "$t" != "$want" ] && { gone=yes; break; }
            fi
            sleep 1
            i=$((i + 1))
        done

        if [ "$gone" = no ]; then
            forced=yes
            kill -KILL "$pid" 2>/dev/null
            i=0
            while [ "$i" -lt 10 ]; do
                if [ ! -d "/proc/$pid" ]; then gone=yes; break; fi
                if state_of "$pid"; then
                    [ "$s" = Z ] && { gone=yes; break; }
                    [ "$t" != "$want" ] && { gone=yes; break; }
                fi
                sleep 1
                i=$((i + 1))
            done
        fi

        if [ "$gone" = yes ]; then
            printf 'outcome=terminated\nsignalled=yes\nforced=%s\n' "$forced"
        else
            printf 'outcome=alive\nsignalled=yes\nforced=%s\n' "$forced"
        fi
        SH;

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
        $facts = [];

        foreach (explode("\n", $output) as $line) {
            [$key, $value] = array_pad(explode('=', trim($line), 2), 2, null);

            if ($value !== null && preg_match('/^[a-z0-9_]+$/', (string) $key) === 1 && ! array_key_exists($key, $facts)) {
                $facts[$key] = trim((string) $value);
            }
        }

        return $facts;
    }
}
