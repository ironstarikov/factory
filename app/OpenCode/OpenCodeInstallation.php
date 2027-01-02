<?php

namespace App\OpenCode;

use App\Execution\WorkspaceOwnership;
use App\Workspaces\CommandResult;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Installing the approved OpenCode runtime into one prepared development
 * environment, and establishing what runtime that environment has.
 *
 * The division of labour is deliberate: OpenCodeDistribution obtains and
 * verifies one executable per host, and this class puts a copy of it into one
 * container and proves that the development user can run it. Neither knows
 * anything about engineering strategies, OpenCode configuration, providers,
 * credentials or servers — this milestone stops at an installed, verified,
 * pinned executable.
 *
 * Five rules shape the implementation:
 *
 * - **The repository does not participate.** No source file, dependency, Dev
 *   Container definition, startup script or Git setting is read or written.
 *   The runtime goes into a Factory-owned directory that the repository has no
 *   business in, and installing it is not part of onboarding or preparation.
 * - **Identity comes from the Factory, never from a caller.** The container is
 *   the one this workspace's prepared environment recorded, re-confirmed with
 *   Docker before anything is copied; no container ID or host path is accepted
 *   as a substitute.
 * - **The platform is the container's, not the host's.** A macOS ARM64 host
 *   runs linux/arm64 containers and a Linux host may run either, so which
 *   executable is needed is read inside the container every time.
 * - **Nothing is repaired.** An installation that is inconsistent, corrupted
 *   or unrecorded is reported and left exactly as it is. There is no automatic
 *   replacement, no retry and no repair.
 * - **A workspace's runtime is pinned.** Once a workspace has a version, it
 *   keeps it. Approving a newer release never upgrades an existing workspace
 *   implicitly, because its native session data may depend on the one it has.
 */
class OpenCodeInstallation
{
    /** Where the installation record lives inside a workspace, beside the checkout. */
    private const DIRECTORY = 'opencode';

    private const MANIFEST = 'installation.json';

    /**
     * Disables OpenCode's own self-update, on every invocation the Factory
     * makes. The executable is root-owned, so an update would fail anyway;
     * this is the supported mechanism for not attempting one.
     */
    private const ENVIRONMENT = ['OPENCODE_DISABLE_AUTOUPDATE' => '1'];

    public function __construct(
        private readonly OpenCodeDistribution $distribution,
        private readonly DevContainers $containers,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Installing
    |--------------------------------------------------------------------------
    */

    /**
     * Install the approved OpenCode release into one prepared environment.
     *
     * Idempotent: an environment that already has the approved version, on the
     * right distribution target, with the digest this workspace recorded, gets
     * its existing installation back without anything being copied. An
     * environment with a *different* version keeps it.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function install(PreparedWorkspace $prepared): InstalledRuntime
    {
        $release = $this->distribution->release();

        try {
            $this->requireUsableTarget($prepared);
            $this->containers->confirmPreparedContainer($prepared);

            $platform = $this->platformOf($prepared);
            $target = $platform->target();

            return $this->withLock($prepared, function () use ($prepared, $release, $target) {
                WorkspaceOwnership::refuse($prepared);

                $existing = $this->established($prepared, $target);

                if ($existing !== null) {
                    if ($existing->version !== $release->version) {
                        throw OpenCodeException::pinnedToAnotherVersion($existing->version, $release->version);
                    }

                    return $existing;
                }

                return $this->place($prepared, $this->distribution->fetch($target));
            });
        } catch (OpenCodeException $e) {
            throw $e
                ->during('installation')
                ->forRelease($release->version)
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * What runtime one prepared environment has, verified, or null when it has
     * none.
     *
     * Read-only in the strict sense this milestone requires: it downloads
     * nothing, installs nothing, repairs nothing, starts no server and invokes
     * no model. It does *execute* the installed executable with "--version",
     * because that — with its digest — is the only honest answer to "what
     * runtime does this workspace have".
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function inspect(PreparedWorkspace $prepared): ?InstalledRuntime
    {
        try {
            $this->requireUsableTarget($prepared);
            $this->containers->confirmPreparedContainer($prepared);

            return $this->established($prepared, null);
        } catch (OpenCodeException $e) {
            throw $e
                ->during('verification')
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * The distribution target one prepared environment needs.
     *
     * Exposed because an administrator wants to know what a container is before
     * deciding which artifacts to fetch for it.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function platformOf(PreparedWorkspace $prepared): ContainerPlatform
    {
        $probe = $this->asDevelopmentUser($prepared, ['sh', '-c', $this->platformProbe()]);

        if ($probe->failed()) {
            throw OpenCodeException::platformNotDetermined('its platform could not be read inside it')
                ->during('platform');
        }

        $facts = $this->parse($probe->output);

        $banner = (string) ($facts['libcbanner'] ?? '');

        // Only an x86 "flags" line, never an ARM "Features" one: an emulated
        // x86-64 container reports its ARM host's, and reading that as an
        // x86-64 CPU's feature set would be reading the wrong machine.
        $reported = (string) ($facts['flags'] ?? '');
        $flags = ' '.strtolower($reported).' ';

        return new ContainerPlatform(
            os: strtolower((string) ($facts['os'] ?? 'unknown')),
            machine: strtolower((string) ($facts['machine'] ?? 'unknown')),
            libc: (string) ($facts['libc'] ?? 'unknown'),
            // Only a version number is kept out of the banner, never the banner
            // itself: it is a string from inside a repository's own container.
            libcVersion: preg_match('/\d+(?:\.\d+)+/', $banner, $m) === 1 ? $m[0] : null,
            cpuFeaturesKnown: trim($reported) !== '',
            sse42: str_contains($flags, ' sse4_2 '),
            popcnt: str_contains($flags, ' popcnt '),
            avx2: str_contains($flags, ' avx2 '),
            libstdcxx: ($facts['libstdcxx'] ?? '') === 'yes',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | What is already there
    |--------------------------------------------------------------------------
    */

    /**
     * The installation this environment already has, fully verified, or null.
     *
     * The order matters. What the container holds is established first, and the
     * recorded manifest is reconciled against it second — never the other way
     * round, because a manifest is a record of something that happened and the
     * container is the fact.
     *
     * @param  DistributionTarget|null  $target  The detected target, when one has been determined.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function established(PreparedWorkspace $prepared, ?DistributionTarget $target): ?InstalledRuntime
    {
        $path = $this->installPath();
        $present = $this->examine($prepared, $path);
        $recorded = $this->readManifest($prepared);

        if ($present['state'] === 'absent') {
            // A record of an installation in *this* container, with no
            // executable there, is an inconsistency rather than a fresh start.
            if ($recorded !== null && $recorded['container_id'] === $prepared->containerId) {
                throw OpenCodeException::installationMissing($path);
            }

            return null;
        }

        if ($present['state'] !== 'present') {
            throw OpenCodeException::unsafeInstallationPath($path, match ($present['state']) {
                'symlink' => 'it is a symbolic link',
                'irregular' => 'it is not a regular file',
                default => 'it could not be examined',
            });
        }

        if ($recorded === null || $recorded['container_id'] !== $prepared->containerId) {
            throw OpenCodeException::unexpectedInstallation($path);
        }

        $installed = DistributionTarget::parse($recorded['target']);

        if ($target !== null && ! $installed->is($target)) {
            throw OpenCodeException::installationInconsistent(sprintf(
                'it was installed for [%s] and this container needs [%s]',
                $installed->name(),
                $target->name(),
            ));
        }

        if (! hash_equals($recorded['executable_sha256'], $present['sha256'])) {
            throw OpenCodeException::executableDigestMismatch($recorded['executable_sha256'], $present['sha256']);
        }

        if ($present['executable'] !== 'yes') {
            throw OpenCodeException::installationInconsistent('the installed executable is not executable');
        }

        $provenance = $this->reconcileProvenance($recorded, $installed);

        $verified = $this->verifyRuntime($prepared, $recorded['version']);

        return (new InstalledRuntime(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            version: $recorded['version'],
            target: $installed,
            executableSha256: $present['sha256'],
            path: $path,
            developmentUser: $prepared->remoteUser,
            installedAt: $recorded['installed_at'],
            asset: $recorded['asset'] === '' ? null : $recorded['asset'],
            archiveSha256: $recorded['archive_sha256'] === '' ? null : $recorded['archive_sha256'],
        ))->asReused([
            sprintf('the recorded installation is this container\'s [%s]', substr($prepared->containerId, 0, 12)),
            sprintf('the executable digest matches the recorded %s', substr($present['sha256'], 0, 12)),
            sprintf('it is owned by %s, mode %s', $present['owner'], $present['mode']),
            ...$provenance,
            ...$verified,
        ]);
    }

    /**
     * Reconcile a recorded installation against the artifact that is approved
     * *now*.
     *
     * Version pinning and artifact approval are two different things, and this
     * is where they are kept apart. A workspace pinned to an older version
     * keeps it, deliberately, and its artifact is not reconciled against an
     * approval that no longer concerns it. A workspace on the approved version
     * is a different case: if the administrator has changed that version's
     * approved digest — a re-tagged release, a corrected checksum, a withdrawn
     * artifact — then the executable in the container was installed from
     * something that is no longer approved, and saying nothing about that
     * would be the wrong silence.
     *
     * An installation whose record predates artifact provenance cannot be
     * reconciled at all: the executable's own digest says nothing about which
     * archive it was extracted from. That limitation is reported as what it
     * is. Nothing is reinstalled, replaced or invented either way.
     *
     * @param  array{version: string, asset: string, archive_sha256: string, ...}  $recorded
     * @return array<int, string>
     *
     * @throws OpenCodeException
     */
    private function reconcileProvenance(array $recorded, DistributionTarget $target): array
    {
        try {
            $release = $this->distribution->release();

            if ($recorded['version'] !== $release->version) {
                return [sprintf(
                    'it is pinned to OpenCode %s, so its artifact was not reconciled against the approval of %s',
                    $recorded['version'],
                    $release->version,
                )];
            }

            $artifact = $release->artifactFor($target);
        } catch (OpenCodeException) {
            return ['the approved release could not be read, so its release artifact was not reconciled'];
        }

        if ($recorded['asset'] === '' || $recorded['archive_sha256'] === '') {
            return [
                'its release artifact is not recorded, so provenance against the current approval could not be '
                    .'established — the installation predates artifact provenance and was left exactly as it is',
            ];
        }

        if ($recorded['asset'] !== $artifact->asset || ! hash_equals($artifact->sha256, $recorded['archive_sha256'])) {
            throw OpenCodeException::installationNotApproved(
                $artifact->asset,
                $artifact->sha256,
                $recorded['archive_sha256'],
            );
        }

        return [sprintf(
            'it was installed from the approved release artifact %s, archive digest %s',
            $artifact->asset,
            substr($artifact->sha256, 0, 12),
        )];
    }

    /*
    |--------------------------------------------------------------------------
    | Putting the executable there
    |--------------------------------------------------------------------------
    */

    /**
     * Transfer, install, verify and record one verified host artifact.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function place(PreparedWorkspace $prepared, CachedArtifact $artifact): InstalledRuntime
    {
        $path = $this->installPath();
        $staged = dirname($path).'/.'.basename($path).'.incoming';

        $this->prepareInstallDirectory($prepared, $path);

        // Straight into the root-owned Factory directory, not through /tmp:
        // a world-writable staging directory inside a repository's own
        // container is a path the repository can get at.
        $this->containers->copyInto($prepared, $artifact->path, $staged, $this->installTimeout());

        $install = $this->asRoot($prepared, ['sh', '-c', <<<'SH'
            staged=$1; final=$2
            if [ -L "$staged" ] || [ ! -f "$staged" ]; then echo 'fail=staged'; exit 1; fi
            chown root:root "$staged" || { echo 'fail=chown'; exit 1; }
            chmod 0755 "$staged" || { echo 'fail=chmod'; exit 1; }
            mv -f "$staged" "$final" || { echo 'fail=move'; exit 1; }
            echo installed
            SH, 'sh', $staged, $path]);

        if ($install->failed()) {
            $this->asRoot($prepared, ['rm', '-f', $staged]);

            throw OpenCodeException::installationFailed(match (trim($install->output)) {
                'fail=staged' => 'the transferred file was not where the transfer put it',
                'fail=chown' => 'it could not be given to root',
                'fail=chmod' => 'it could not be made executable',
                'fail=move' => 'it could not be moved into the approved location',
                default => 'the privileged installation step did not complete',
            });
        }

        $present = $this->examine($prepared, $path);

        if ($present['state'] !== 'present') {
            throw OpenCodeException::installationFailed('no regular file is at the approved location afterwards');
        }

        if (! hash_equals($artifact->executableSha256, $present['sha256'])) {
            throw OpenCodeException::executableDigestMismatch($artifact->executableSha256, $present['sha256']);
        }

        $verified = $this->verifyRuntime($prepared, $artifact->version);

        $runtime = new InstalledRuntime(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            version: $artifact->version,
            target: $artifact->target,
            executableSha256: $present['sha256'],
            path: $path,
            developmentUser: $prepared->remoteUser,
            installedAt: now()->toIso8601String(),
            asset: $artifact->asset,
            archiveSha256: $artifact->archiveSha256,
            verified: [
                sprintf('the verified host artifact %s was transferred', substr($artifact->executableSha256, 0, 12)),
                sprintf('it is installed at %s, owned by %s, mode %s', $path, $present['owner'], $present['mode']),
                'its digest inside the container matches the host artifact',
                ...$verified,
            ],
        );

        $this->writeManifest($prepared, $runtime);

        return $runtime;
    }

    /**
     * Make the Factory's runtime directory, refusing to follow anything.
     *
     * Narrowly scoped: only the Factory's own directory and the one below it
     * are created and given to root. Nothing above them is modified, nothing
     * else in the container is touched, and a path component that has been
     * replaced with a symbolic link stops the installation rather than being
     * followed.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function prepareInstallDirectory(PreparedWorkspace $prepared, string $path): void
    {
        $binary = dirname($path);
        $runtime = dirname($binary);

        $result = $this->asRoot($prepared, ['sh', '-c', <<<'SH'
            runtime=$1; bin=$2
            for d in "$(dirname "$runtime")" "$runtime" "$bin"; do
                if [ -L "$d" ]; then echo 'unsafe=symlink'; exit 1; fi
                if [ -e "$d" ] && [ ! -d "$d" ]; then echo 'unsafe=notdirectory'; exit 1; fi
            done
            mkdir -p "$bin" || { echo 'unsafe=create'; exit 1; }
            chown root:root "$runtime" "$bin" || { echo 'unsafe=own'; exit 1; }
            chmod 0755 "$runtime" "$bin" || { echo 'unsafe=mode'; exit 1; }
            echo ready
            SH, 'sh', $runtime, $binary]);

        if ($result->failed()) {
            throw match (trim($result->output)) {
                'unsafe=symlink' => OpenCodeException::unsafeInstallationPath($path, 'one of its directories is a symbolic link'),
                'unsafe=notdirectory' => OpenCodeException::unsafeInstallationPath($path, 'one of its directories is not a directory'),
                'unsafe=create' => OpenCodeException::installationFailed('the Factory runtime directory could not be created'),
                'unsafe=own', 'unsafe=mode' => OpenCodeException::installationFailed('the Factory runtime directory could not be given to root'),
                default => OpenCodeException::installationFailed('the Factory runtime directory could not be prepared'),
            };
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Verification
    |--------------------------------------------------------------------------
    */

    /**
     * Run the installed executable as the development user and require it to
     * report the expected version.
     *
     * "--version" and nothing else. No server is started, no model is invoked,
     * no provider credential exists to supply — and because any OpenCode CLI
     * command that is *not* "--version" may register a background service on a
     * random port, the absence of one afterwards is asserted rather than
     * assumed.
     *
     * @return array<int, string> What was verified.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function verifyRuntime(PreparedWorkspace $prepared, string $expected): array
    {
        $result = $this->asDevelopmentUser($prepared, [$this->installPath(), '--version']);

        if ($result->failed()) {
            throw OpenCodeException::runtimeExecutionFailed(
                $result->exitCode === 126 || str_contains($result->errorOutput, 'Permission denied')
                    ? 'the development user may not execute it'
                    : 'it exited with an error instead of reporting its version'
            );
        }

        if (preg_match('/\bv?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)\b/', trim($result->output), $matches) !== 1) {
            throw OpenCodeException::runtimeExecutionFailed('it reported no recognisable version');
        }

        if ($matches[1] !== $expected) {
            throw OpenCodeException::versionMismatch($expected, $matches[1]);
        }

        $this->confirmNoRuntimeRunning($prepared);

        return [
            sprintf('the development user [%s] executed it', $prepared->remoteUser),
            sprintf('it reports version %s', $matches[1]),
            'no OpenCode service is left running in the container',
        ];
    }

    /**
     * Require positive confirmation that no OpenCode process is running in the
     * container.
     *
     * Absence has to be *established*, not inferred. A probe that failed, a
     * container with no readable process table, and a probe whose output is
     * not one of the two answers it is allowed to give are all "unknown" — and
     * unknown is not "no". Reading a failure as an absence is how a
     * configuration change lands on a live runtime, so each of those is its
     * own reported failure rather than a silent pass.
     *
     * The probe therefore has to say how much of the process table it actually
     * read, not only what it found there. Its first version skipped every
     * entry whose "cmdline" it could not read and then reported "running=no",
     * so a process table the development user cannot see would have been
     * reported as confirmed absence. Three things are measured instead:
     *
     * - **Entries it could not read.** Distinguished from the ordinary race in
     *   which a process exits between the directory listing and the read: that
     *   leaves no directory behind and is not counted, while an entry that is
     *   still there and still unreadable is.
     * - **Whether it can see itself.** The probe's own shell is a process in
     *   that table. If its own entry is not among the ones enumerated, the
     *   enumeration is not describing this container's processes and nothing
     *   it reports means anything.
     * - **Whether "/proc" hides other users' processes.** Under hidepid, a
     *   runtime started by another user is not merely unreadable, it is not
     *   listed at all — so there is nothing to count, and the only honest
     *   answer is that absence could not be established from in here.
     *
     * None of this stops or owns a running server; it establishes whether one
     * is there. Ownership and termination belong to the server lifecycle.
     *
     * Read out of "/proc" rather than with pgrep, which plenty of slim images
     * do not have, and matched on argv[0] alone so that the probe cannot match
     * itself.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function confirmNoRuntimeRunning(PreparedWorkspace $prepared): void
    {
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
            if [ ! -d /proc/1 ]; then echo 'probe=unavailable'; exit 1; fi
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
            found=no
            seen=0
            unreadable=0
            self=no
            for d in /proc/[0-9]*; do
                # A directory that is gone is a process that exited between the
                # listing and the read, which is ordinary and says nothing.
                [ -d "$d" ] || continue
                seen=$((seen + 1))
                [ "$d" = "/proc/$$" ] && self=yes
                if [ ! -r "$d/cmdline" ]; then
                    unreadable=$((unreadable + 1))
                    continue
                fi
                argv0=$(head -c 4096 "$d/cmdline" 2>/dev/null | tr '\0' '\n' | head -n 1)
                case "$argv0" in */opencode|opencode) found=yes ;; esac
            done
            printf 'probe=ok\nhidden=%s\nseen=%s\nunreadable=%s\nself=%s\nrunning=%s\n' \
                "$hidden" "$seen" "$unreadable" "$self" "$found"
            SH]);

        if ($result->failed()) {
            throw OpenCodeException::runtimeStateUnknown('the process probe did not complete inside the container');
        }

        $facts = $this->parse($result->output);

        if (($facts['probe'] ?? '') !== 'ok') {
            throw OpenCodeException::runtimeStateUnknown('the container has no readable process table');
        }

        $running = $facts['running'] ?? '';

        // A positive sighting is reported as what it is whatever else the
        // probe could not read: finding a runtime is never uncertain.
        if ($running === 'yes') {
            throw OpenCodeException::strayService();
        }

        if ($running !== 'no') {
            throw OpenCodeException::runtimeStateUnknown('the process probe answered with something else');
        }

        self::requireCompleteProcessTable($facts);
    }

    /**
     * Fail unless the probe actually enumerated the container's processes.
     *
     * Everything here turns "the probe found nothing" into "there is nothing",
     * and each of these says that step cannot be taken.
     *
     * @param  array<string, string>  $facts
     *
     * @throws OpenCodeException
     */
    private static function requireCompleteProcessTable(array $facts): void
    {
        if (($facts['self'] ?? '') !== 'yes') {
            throw OpenCodeException::runtimeStateUnknown(
                'the process probe did not find its own process in the table it enumerated, so what it enumerated is '
                    .'not this container\'s processes'
            );
        }

        if (($facts['hidden'] ?? '') !== 'no') {
            throw OpenCodeException::runtimeStateUnknown(
                '"/proc" in this container does not list the processes of other users, so a runtime started by '
                    .'another user would not appear in the probe at all'
            );
        }

        $seen = $facts['seen'] ?? '';
        $unreadable = $facts['unreadable'] ?? '';

        if (preg_match('/^\d+$/', $seen) !== 1 || preg_match('/^\d+$/', $unreadable) !== 1) {
            throw OpenCodeException::runtimeStateUnknown('the process probe did not report how much of the process table it read');
        }

        if ((int) $unreadable > 0) {
            throw OpenCodeException::runtimeStateUnknown(sprintf(
                '%d of the %d process entries in the container could not be read, and an unreadable entry is not an '
                    .'absent runtime',
                (int) $unreadable,
                (int) $seen,
            ));
        }
    }

    /**
     * What is at the installation path inside the container, as the
     * development user sees it.
     *
     * @return array{state: string, sha256: string, executable: string, owner: string, mode: string}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function examine(PreparedWorkspace $prepared, string $path): array
    {
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
            path=$1
            if [ -L "$path" ]; then echo 'state=symlink'; exit 0; fi
            if [ ! -e "$path" ]; then echo 'state=absent'; exit 0; fi
            if [ ! -f "$path" ]; then echo 'state=irregular'; exit 0; fi
            echo 'state=present'
            printf 'sha256=%s\n' "$(sha256sum "$path" | cut -d' ' -f1)"
            if [ -x "$path" ]; then echo 'executable=yes'; else echo 'executable=no'; fi
            printf 'owner=%s\n' "$(stat -c '%U:%G' "$path" 2>/dev/null || echo unknown)"
            printf 'mode=%s\n' "$(stat -c '%a' "$path" 2>/dev/null || echo unknown)"
            SH, 'sh', $path]);

        if ($result->failed()) {
            throw OpenCodeException::installationFailed('the installation location could not be examined');
        }

        $facts = $this->parse($result->output);
        $state = (string) ($facts['state'] ?? 'unknown');
        $digest = strtolower((string) ($facts['sha256'] ?? ''));

        if ($state === 'present' && preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
            throw OpenCodeException::installationFailed('the installed executable could not be hashed inside the container');
        }

        return [
            'state' => $state,
            'sha256' => $digest,
            'executable' => (string) ($facts['executable'] ?? 'no'),
            'owner' => preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', (string) ($facts['owner'] ?? '')) === 1 ? (string) $facts['owner'] : 'unknown',
            'mode' => preg_match('/^[0-7]{3,4}$/', (string) ($facts['mode'] ?? '')) === 1 ? (string) $facts['mode'] : 'unknown',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | The workspace's own installation record
    |--------------------------------------------------------------------------
    |
    | One small JSON file beside the checkout — never inside it — recording
    | which runtime this workspace has. It is not an entity, not a table and
    | not a cache: it is what lets a later process say which version a workspace
    | is pinned to, and it is never treated as evidence that the executable
    | still exists or still matches.
    |
    */

    /** Where one workspace's installation record lives. */
    public function manifestPath(PreparedWorkspace $prepared): string
    {
        return $prepared->workspace->path.DIRECTORY_SEPARATOR.self::DIRECTORY.DIRECTORY_SEPARATOR.self::MANIFEST;
    }

    /**
     * The recorded installation, or null when there is none to read.
     *
     * A record that cannot be parsed, or that describes another workspace, is
     * refused rather than ignored: it is the Factory's own file, and quietly
     * overwriting one it cannot read would be a repair.
     *
     * @return array{container_id: string, version: string, target: string, executable_sha256: string, installed_at: string, asset: string, archive_sha256: string}|null
     *
     * @throws OpenCodeException
     */
    private function readManifest(PreparedWorkspace $prepared): ?array
    {
        $path = $this->manifestPath($prepared);

        if (! is_file($path)) {
            return null;
        }

        $manifest = json_decode((string) @file_get_contents($path), true);

        if (! is_array($manifest)) {
            throw OpenCodeException::manifestNotReadable('it is not readable as JSON');
        }

        $version = (string) ($manifest['version'] ?? '');
        $target = (string) ($manifest['target'] ?? '');
        $digest = strtolower((string) ($manifest['executable_sha256'] ?? ''));
        $container = (string) ($manifest['container_id'] ?? '');

        if ((string) ($manifest['workspace_id'] ?? '') !== $prepared->workspaceId()) {
            throw OpenCodeException::installationInconsistent('the record beside this workspace names a different workspace');
        }

        if ($version === ''
            || ! in_array($target, DistributionTarget::supported(), true)
            || preg_match('/^[0-9a-f]{64}$/', $digest) !== 1
            || preg_match('/^[0-9a-f]{64}$/', $container) !== 1) {
            throw OpenCodeException::manifestNotReadable('it does not describe a complete installation');
        }

        return [
            'container_id' => $container,
            'version' => $version,
            'target' => $target,
            'executable_sha256' => $digest,
            'installed_at' => (string) ($manifest['installed_at'] ?? ''),
            // Written since artifact provenance was recorded. An older record
            // has neither, and that is reported rather than filled in.
            'asset' => (string) ($manifest['asset'] ?? ''),
            'archive_sha256' => strtolower((string) ($manifest['archive_sha256'] ?? '')),
        ];
    }

    /** @throws OpenCodeException */
    private function writeManifest(PreparedWorkspace $prepared, InstalledRuntime $runtime): void
    {
        $path = $this->manifestPath($prepared);
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::manifestNotWritable(sprintf('[%s] could not be created', $directory));
        }

        $staged = $path.'.incoming';

        $written = @file_put_contents($staged, (string) json_encode(
            $runtime->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        if ($written === false || ! @rename($staged, $path)) {
            @unlink($staged);

            throw OpenCodeException::manifestNotWritable(sprintf('[%s] could not be written', $path));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Guards and plumbing
    |--------------------------------------------------------------------------
    */

    /**
     * Refuse a recorded environment that cannot be an installation target.
     *
     * Everything here is the Factory's own persisted identity, so a failure is
     * a Factory Request whose recorded environment is unusable — not a caller
     * passing something odd, because callers cannot pass anything at all.
     *
     * @throws OpenCodeException
     */
    private function requireUsableTarget(PreparedWorkspace $prepared): void
    {
        if (preg_match('/^[0-9a-f]{64}$/', $prepared->containerId) !== 1) {
            throw OpenCodeException::invalidWorkspaceIdentity('it records no usable container identity');
        }

        if (($prepared->idLabels[DevContainers::WORKSPACE_LABEL] ?? null) !== $prepared->workspaceId()) {
            throw OpenCodeException::invalidWorkspaceIdentity('its container identity labels do not name this workspace');
        }

        if ($prepared->remoteUser === '') {
            throw OpenCodeException::unsupportedDevelopmentUser('the prepared environment records none');
        }

        if ($prepared->remoteUser === 'root') {
            throw OpenCodeException::unsupportedDevelopmentUser(
                'it is root, and the Factory does not run OpenCode as root'
            );
        }

        if (preg_match('/^[a-z_][a-z0-9_-]*$/', $prepared->remoteUser) !== 1) {
            throw OpenCodeException::unsupportedDevelopmentUser('it is not a usable user name');
        }

        $path = $this->installPath();

        if (! str_starts_with($path, '/') || str_contains($path, '..') || substr_count($path, '/') < 3) {
            throw OpenCodeException::unsafeInstallationPath($path, 'it is not an absolute path inside a Factory runtime directory');
        }
    }

    /**
     * Hold one workspace's installation while it is being changed.
     *
     * The same mechanism the artifact cache uses, for the same reason: two
     * installations into one workspace must not interleave, and a lock file
     * beside the workspace is the simplest thing that cannot be got wrong.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws OpenCodeException
     */
    private function withLock(PreparedWorkspace $prepared, callable $callback): mixed
    {
        return WorkspaceLock::hold(
            dirname($this->manifestPath($prepared)),
            fn () => OpenCodeException::installationBusy($prepared->workspaceId()),
            $callback(...),
        );
    }

    /** @throws WorkspaceException */
    private function asRoot(PreparedWorkspace $prepared, array $command): CommandResult
    {
        return $this->containers->executeAsRoot($prepared, $command, $this->installTimeout());
    }

    /** @throws WorkspaceException */
    private function asDevelopmentUser(PreparedWorkspace $prepared, array $command): CommandResult
    {
        return $this->containers->executeAsDevelopmentUser(
            $prepared,
            $command,
            self::ENVIRONMENT,
            $this->installTimeout(),
        );
    }

    /**
     * The probe that establishes what a container can run.
     *
     * One POSIX shell script, no interpolation, printing "key=value" lines that
     * the caller parses strictly. It reads; it installs nothing and writes
     * nothing.
     */
    private function platformProbe(): string
    {
        return <<<'SH'
            printf 'os=%s\n' "$(uname -s 2>/dev/null || echo unknown)"
            printf 'machine=%s\n' "$(uname -m 2>/dev/null || echo unknown)"
            banner=$(ldd --version 2>&1 | head -n 1)
            libc=unknown
            case "$banner" in
                *musl*|*MUSL*) libc=musl ;;
                *GLIBC*|*glibc*|*"GNU libc"*) libc=glibc ;;
            esac
            if [ "$libc" = unknown ]; then
                for p in /lib/ld-musl-*.so.1; do
                    if [ -e "$p" ]; then libc=musl; fi
                done
            fi
            if [ "$libc" = unknown ]; then
                for p in /lib/libc.so.6 /lib64/libc.so.6 /lib/*/libc.so.6; do
                    if [ -e "$p" ]; then libc=glibc; fi
                done
            fi
            printf 'libc=%s\n' "$libc"
            printf 'libcbanner=%s\n' "$banner"
            printf 'flags=%s\n' "$(grep -m 1 -E '^flags[[:space:]]*:' /proc/cpuinfo 2>/dev/null)"
            libstdcxx=no
            for p in /usr/lib/libstdc++.so.6 /usr/lib64/libstdc++.so.6 /lib/libstdc++.so.6 /usr/lib/*/libstdc++.so.6; do
                if [ -e "$p" ]; then libstdcxx=yes; fi
            done
            printf 'libstdcxx=%s\n' "$libstdcxx"
            SH;
    }

    /**
     * "key=value" lines from a probe, as a map.
     *
     * Only the first "=" splits, and only the first occurrence of a key counts,
     * so nothing a value contains can introduce a key.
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

    /** Where the executable goes inside a prepared container. */
    public function installPath(): string
    {
        return (string) config('factory.opencode.install_path');
    }

    private function installTimeout(): int
    {
        return (int) config('factory.opencode.install_timeout');
    }
}
