<?php

namespace App\OpenCode;

use App\Workspaces\CommandResult;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Reading and signalling processes inside a prepared container.
 *
 * Extracted from the server lifecycle because the API transport needs exactly
 * the same three operations for a different kind of process. A stream's
 * transport subprocess has to be identified and terminated by the same rules a
 * server does — the pinned executable, the development user, a marker in the
 * process environment — and the host-side client cannot be trusted to do it:
 * killing a "docker exec" leaves the in-container process running, which was
 * measured, not assumed.
 *
 * Nothing here is server-specific any more. A caller supplies the marker
 * *variable* as well as the marker, so the server lifecycle's claim on a
 * process and the transport's claim on one are separate namespaces that can
 * never sweep up each other's processes: terminating every stream client in a
 * container must not be able to signal the server those streams are reading
 * from, and the only thing standing between those two outcomes is which
 * variable the sweep looks for.
 *
 * The probes themselves are POSIX shell, with no pgrep, no awk and no
 * bashisms, because plenty of slim images have none of them. Each reports
 * "key=value" lines and nothing else, and none of them ever prints the
 * contents of a process environment — only whether it contains one known
 * marker. The start time of a process is read out of "/proc/<pid>/stat" field
 * 22, taken from after the *last* ") " in the line, because a process's own
 * name sits in parentheses in field 2 and may contain anything, including
 * that.
 *
 * Every operation reports how much of the process table it actually read
 * rather than only what it found there. That distinction is the difference
 * between "there is nothing" and "the probe found nothing", and the second is
 * never allowed to stand in for the first.
 */
class ContainerProcesses
{
    /**
     * What stands in for a start time that was never recorded.
     *
     * A word rather than an empty string: a development command is an argument
     * array of non-empty arguments, and an empty one is refused before it
     * reaches Docker.
     */
    public const NO_START_TIME = 'none';

    public function __construct(
        private readonly DevContainers $containers,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Identifying
    |--------------------------------------------------------------------------
    */

    /**
     * Whether the process at one id is the process that was launched.
     *
     * Four facts, not one: the pinned executable as argv[0], the development
     * user's uid, the recorded start time in clock ticks, and the marker in the
     * process environment. A port is checked too when one is given, because a
     * server is addressed by it.
     *
     * @param  string|null  $wantTicks  The recorded start time, or null to accept any.
     * @param  int|null  $port  A port the process must have been invoked with, when one applies.
     * @return array{state: string, because: string}
     *
     * @throws WorkspaceException
     */
    public function identify(
        PreparedWorkspace $prepared,
        int $pid,
        ?string $wantTicks,
        string $variable,
        string $marker,
        string $executable,
        ?int $port = null,
        string $developmentUser = '',
        ?int $timeout = null,
    ): array {
        $result = $this->run($prepared, ['sh', '-c', self::IDENTITY_PROBE, 'sh',
            (string) $pid,
            $wantTicks ?? self::NO_START_TIME,
            $marker,
            $port === null ? self::NO_START_TIME : (string) $port,
            $executable,
            $variable,
        ], $timeout);

        if ($result->failed()) {
            return ['state' => 'unknown', 'because' => 'the process probe did not complete inside the container'];
        }

        $facts = self::parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            return ['state' => 'unknown', 'because' => 'the container has no readable process table'];
        }

        return match ((string) ($facts['alive'] ?? '')) {
            'no' => ['state' => 'gone', 'because' => sprintf('there is no process %d in the container', $pid)],
            'zombie' => ['state' => 'gone', 'because' => sprintf('process %d has terminated and not yet been reaped', $pid)],
            'recycled' => ['state' => 'gone', 'because' => sprintf(
                'process %d started at a different time from the one recorded, so the recorded process is gone and '
                    .'its id has been reused',
                $pid,
            )],
            'yes' => $this->matchIdentity($facts, $pid, $executable, $port, $developmentUser),
            default => ['state' => 'unknown', 'because' => sprintf(
                'what is at process %d in the container could not be established',
                $pid,
            )],
        };
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{state: string, because: string}
     */
    private function matchIdentity(
        array $facts,
        int $pid,
        string $executable,
        ?int $port,
        string $developmentUser,
    ): array {
        if (($facts['argv0'] ?? '') !== $executable) {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d is not the pinned executable [%s]',
                $pid,
                $executable,
            )];
        }

        if (($facts['uid'] ?? '') === '' || ($facts['uid'] ?? '') !== ($facts['me'] ?? "\0")) {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d does not run as the development user [%s]',
                $pid,
                $developmentUser,
            )];
        }

        if ($port !== null && ($facts['port'] ?? '') !== 'yes') {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d was not invoked with the recorded port %d',
                $pid,
                $port,
            )];
        }

        if (($facts['marker'] ?? '') === 'unknown') {
            return ['state' => 'unknown', 'because' => sprintf(
                'the environment of process %d could not be read, so its launch marker could not be checked',
                $pid,
            )];
        }

        if (($facts['marker'] ?? '') !== 'yes') {
            return ['state' => 'mismatch', 'because' => sprintf(
                'process %d does not carry this lifecycle\'s launch marker',
                $pid,
            )];
        }

        return ['state' => 'owned', 'because' => $port === null
            ? sprintf(
                'process %d is [%s], runs as the development user, carries this lifecycle\'s launch marker and '
                    .'started at the recorded time',
                $pid,
                $executable,
            )
            : sprintf(
                'process %d is [%s], runs as the development user, was invoked with port %d, carries this '
                    .'lifecycle\'s launch marker and started at the recorded time',
                $pid,
                $executable,
                $port,
            )];
    }

    /*
    |--------------------------------------------------------------------------
    | Sweeping
    |--------------------------------------------------------------------------
    */

    /**
     * Every process in the container that is the pinned executable and carries
     * one marker.
     *
     * @return array{state: string, because: string, pids: array<int, int>}
     *
     * @throws WorkspaceException
     */
    public function sweep(
        PreparedWorkspace $prepared,
        string $variable,
        string $marker,
        string $executable,
        ?int $timeout = null,
    ): array {
        $result = $this->run($prepared, ['sh', '-c', self::SWEEP_PROBE, 'sh',
            $marker,
            $executable,
            $variable,
        ], $timeout);

        $unknown = static fn (string $because): array => ['state' => 'unknown', 'because' => $because, 'pids' => []];

        if ($result->failed()) {
            return $unknown('the marker sweep did not complete inside the container');
        }

        $facts = self::parse($result->output);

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

    /*
    |--------------------------------------------------------------------------
    | Concluding a launch
    |--------------------------------------------------------------------------
    */

    /**
     * Establish that one launch can no longer create a process.
     *
     * A sweep that finds nothing says nothing about a launch that has not
     * happened yet, and that was measured: Docker held a launch request past
     * the host client's death and performed it after the container had been
     * swept clear. So the launch and this operation compete for one directory,
     * whose creation is atomic. If this creates it, the launch will find it
     * there whenever it arrives and do nothing. If the launch got there first,
     * then it is over once no process is performing it.
     *
     * It answers for the launch and not for what the launch created, so a
     * caller sweeps for a server **after** this and never before.
     *
     * @return array{state: string, because: string} "concluded", or "unknown".
     *
     * @throws WorkspaceException
     */
    public function concludeLaunch(
        PreparedWorkspace $prepared,
        ?string $claim,
        string $variable,
        string $marker,
        ?int $timeout = null,
    ): array {
        $unknown = static fn (string $because): array => ['state' => 'unknown', 'because' => $because];

        if ($claim === null) {
            return $unknown(
                'the launch was recorded without a claim it could be refused by, so nothing rules out its still '
                    .'being performed'
            );
        }

        $result = $this->run($prepared, ['sh', '-c', self::LAUNCH_CONCLUSION, 'sh', $claim, $marker, $variable], $timeout);

        if ($result->failed()) {
            return $unknown('whether the launch can still be performed could not be asked inside the container');
        }

        $facts = self::parse($result->output);

        return match (true) {
            ($facts['claim'] ?? '') === 'revoked' => [
                'state' => 'concluded',
                'because' => 'the launch had not begun and was revoked, so it can no longer begin',
            ],
            ($facts['claim'] ?? '') !== 'taken' => $unknown('the launch could be neither revoked nor found to have begun'),
            ($facts['self'] ?? '') !== 'yes' || ($facts['unreadable'] ?? '') !== '0' => $unknown(
                'the launch had begun and the process table could not be read well enough to say that it is over'
            ),
            ($facts['launching'] ?? '') !== '' => $unknown(sprintf(
                'the launch is still being performed by process(es) %s',
                $facts['launching'],
            )),
            default => [
                'state' => 'concluded',
                'because' => 'the launch had begun and no process is performing it any more',
            ],
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Residue
    |--------------------------------------------------------------------------
    */

    /**
     * The development user's processes that the container's init has adopted.
     *
     * The honest half of an answer nobody can give in full. When a server is
     * terminated, the processes it started as children die with it — the study
     * measured a `sleep 600` and its `bash` parent both gone the instant their
     * session was interrupted. What it explicitly did **not** measure is a
     * shell tool call made with `background: true` or `persistent: true`, or a
     * persistent PTY, both of which the runtime advertises and either of which
     * may be re-parented to PID 1 and outlive everything.
     *
     * A process re-parented to PID 1 is the observable signature of exactly
     * that: it had a parent, the parent is gone, and init adopted it. So this
     * enumerates them — owned by the development user, alive, not the probe's
     * own, not init itself — and a caller that took one of these lists
     * **before** interrupting and another **after** terminating can name the
     * processes that were adopted in between.
     *
     * What it deliberately does not do is claim any of them is the runtime's.
     * The list is processes, not provenance: a container may legitimately run
     * the development user's own daemons, and nothing in a process table says
     * which engineering invocation started what. Whether a survivor carries
     * the pinned executable's path is reported, because that one *is*
     * attributable; everything else is reported as what it is, which is an
     * unattributed process that appeared while the Factory was stopping
     * something.
     *
     * No argument list, no environment and no process name is ever printed —
     * only a process id and whether its `argv[0]` is the pinned executable.
     *
     * @return array{state: string, because: string, orphans: array<int, array{pid: int, runtime: bool}>}
     *
     * @throws WorkspaceException
     */
    public function residue(PreparedWorkspace $prepared, string $executable, ?int $timeout = null): array
    {
        $result = $this->run($prepared, ['sh', '-c', self::RESIDUE_PROBE, 'sh', $executable], $timeout);

        $unknown = static fn (string $because): array => ['state' => 'unknown', 'because' => $because, 'orphans' => []];

        if ($result->failed()) {
            return $unknown('the residue probe did not complete inside the container');
        }

        $facts = self::parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            return $unknown('the container has no readable process table');
        }

        if (($facts['self'] ?? '') !== 'yes') {
            return $unknown(
                'the residue probe did not find its own process in the table it enumerated, so what it enumerated is '
                    .'not this container\'s processes'
            );
        }

        if (($facts['hidden'] ?? '') !== 'no') {
            return $unknown(
                '"/proc" in this container does not list other users\' processes, so a process the runtime left '
                    .'behind need not appear in it at all'
            );
        }

        if (preg_match('/^\d+$/', (string) ($facts['unreadable'] ?? '')) !== 1
            || preg_match('/^\d+$/', (string) ($facts['seen'] ?? '')) !== 1) {
            return $unknown('the residue probe did not report how much of the process table it read');
        }

        if ((int) $facts['unreadable'] > 0) {
            return $unknown(sprintf(
                '%d of the %d process entries in the container could not be read, and an unreadable entry is not an '
                    .'absent survivor',
                (int) $facts['unreadable'],
                (int) $facts['seen'],
            ));
        }

        $orphans = [];

        foreach (array_filter(explode(',', (string) ($facts['orphans'] ?? ''))) as $entry) {
            [$pid, $kind] = array_pad(explode(':', $entry, 2), 2, '');

            if ((int) $pid > 0) {
                $orphans[] = ['pid' => (int) $pid, 'runtime' => $kind === 'runtime'];
            }
        }

        return [
            'state' => 'read',
            'because' => $orphans === []
                ? sprintf(
                    'all %d process entries in the container were read and none of the development user\'s processes '
                        .'has been adopted by init',
                    (int) $facts['seen'],
                )
                : sprintf(
                    'process(es) %s in the container are the development user\'s and have been adopted by init',
                    implode(', ', array_map(fn (array $o) => (string) $o['pid'], $orphans)),
                ),
            'orphans' => $orphans,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Terminating
    |--------------------------------------------------------------------------
    */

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
     * @param  string|null  $wantTicks  The recorded start time, or null when a launch never recorded one.
     * @return array{state: string, because: string, signalled: bool, forced: bool}
     *
     * @throws WorkspaceException
     */
    public function terminate(
        PreparedWorkspace $prepared,
        int $pid,
        ?string $wantTicks,
        string $variable,
        string $marker,
        string $executable,
        int $grace,
    ): array {
        $result = $this->run($prepared, ['sh', '-c', self::TERMINATION, 'sh',
            (string) $pid,
            $wantTicks ?? self::NO_START_TIME,
            $marker,
            $executable,
            (string) $grace,
            $variable,
        ], $grace + 60);

        $uncertain = static fn (string $because): array => [
            'state' => 'uncertain', 'because' => $because, 'signalled' => false, 'forced' => false,
        ];

        if ($result->failed()) {
            return $uncertain('the termination command did not complete inside the container');
        }

        $facts = self::parse($result->output);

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
                    ? sprintf('process %d did not stop within %d seconds of SIGTERM and was terminated with SIGKILL, which was confirmed', $pid, $grace)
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
                'because' => sprintf('process %d is not the pinned executable [%s]; nothing was signalled', $pid, $executable),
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
    | Plumbing
    |--------------------------------------------------------------------------
    */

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
    private function run(PreparedWorkspace $prepared, array $command, ?int $timeout): CommandResult
    {
        return $this->containers->executeAsDevelopmentUser($prepared, $command, timeout: $timeout);
    }

    /**
     * "key=value" lines from a probe, as a map.
     *
     * @return array<string, string>
     */
    public static function parse(string $output): array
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

    /*
    |--------------------------------------------------------------------------
    | The container probes themselves
    |--------------------------------------------------------------------------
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

    /**
     * The launch is performed by the shell that was given the claim's path,
     * and for an instant by the "nohup" it starts the server through. A tool
     * the server itself started inherits the marker and is neither.
     */
    private const LAUNCH_CONCLUSION = <<<'SH'
        claim=$1; marker=$2; var=$3
        if mkdir "$claim" 2>/dev/null; then printf 'claim=revoked\n'; exit 0; fi
        [ -d "$claim" ] || { printf 'claim=unavailable\n'; exit 0; }
        me=$(id -u)
        unreadable=0
        self=no
        launching=
        for d in /proc/[0-9]*; do
            [ -d "$d" ] || continue
            [ "$d" = "/proc/$$" ] && { self=yes; continue; }
            argv0=$(tr '\0' '\n' < "$d/cmdline" 2>/dev/null | head -n 1)
            [ "$argv0" = nohup ] || tr '\0' '\n' < "$d/cmdline" 2>/dev/null | grep -qxF -- "$claim" || continue
            uid=$(grep '^Uid:' "$d/status" 2>/dev/null | head -n 1 | tr -s '\011 ' ' ' | cut -d' ' -f2)
            [ "$uid" = "$me" ] || continue
            if [ ! -r "$d/environ" ]; then [ -d "$d" ] && unreadable=$((unreadable + 1)); continue; fi
            if tr '\0' '\n' < "$d/environ" 2>/dev/null | grep -qxF -- "$var=$marker"; then
                launching="$launching,${d#/proc/}"
            fi
        done
        printf 'claim=taken\nself=%s\nunreadable=%s\nlaunching=%s\n' "$self" "$unreadable" "${launching#,}"
        SH;

    private const RESIDUE_PROBE = <<<'SH'
        bin=$1
        [ -d /proc/1 ] || { printf 'probe=unavailable\n'; exit 0; }
        me=$(id -u)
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
        orphans=
        for d in /proc/[0-9]*; do
            [ -d "$d" ] || continue
            pid=${d#/proc/}
            seen=$((seen + 1))
            # The probe, the probe's own parent and init are not survivors of
            # anything: this command is itself a process in the table it reads.
            [ "$pid" = "$$" ] && { self=yes; continue; }
            [ "$pid" = "$PPID" ] && continue
            [ "$pid" = 1 ] && continue
            if [ ! -r "$d/stat" ]; then unreadable=$((unreadable + 1)); continue; fi
            line=$(cat "$d/stat" 2>/dev/null) || { unreadable=$((unreadable + 1)); continue; }
            rest=${line##*') '}
            # A process that has exited and not been reaped is not running.
            [ "$(printf '%s' "$rest" | cut -d' ' -f1)" = Z ] && continue
            # Field 4 of "stat" is the parent, and 1 is init having adopted it.
            [ "$(printf '%s' "$rest" | cut -d' ' -f2)" = 1 ] || continue
            uid=$(grep '^Uid:' "$d/status" 2>/dev/null | head -n 1 | tr -s '\011 ' ' ' | cut -d' ' -f2)
            [ -n "$uid" ] && [ "$uid" = "$me" ] || continue
            argv0=$(head -c 4096 "$d/cmdline" 2>/dev/null | tr '\0' '\n' | head -n 1)
            if [ "$argv0" = "$bin" ]; then
                orphans="$orphans,$pid:runtime"
            else
                orphans="$orphans,$pid:other"
            fi
        done
        printf 'probe=ok\nhidden=%s\nseen=%s\nunreadable=%s\nself=%s\norphans=%s\n' \
            "$hidden" "$seen" "$unreadable" "$self" "${orphans#,}"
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
}
