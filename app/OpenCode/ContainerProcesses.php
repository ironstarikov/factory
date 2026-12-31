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
