<?php

namespace App\OpenCode;

use RuntimeException;

/**
 * An OpenCode runtime that could not be distributed, installed or verified.
 *
 * Written to the same rules as WorkspaceException, and deliberately a separate
 * class rather than a subclass of it: a runtime that will not install is not a
 * workspace that will not prepare, and nothing that reports one should be able
 * to catch the other by accident.
 *
 * One named constructor per way this fails, each writing its own sentence in
 * full. Nothing a subprocess printed is interpolated into one — a download
 * echoes its URL, a container command echoes paths the repository chose, and
 * failures are classified by *how* they failed rather than quoted from what
 * they said.
 */
class OpenCodeException extends RuntimeException
{
    /**
     * Which named failure this is, as a stable machine-readable slug.
     *
     * The snake_case name of the constructor that built it. A caller that has
     * to distinguish an unsupported CPU from a digest mismatch reads this, not
     * the sentence.
     */
    public ?string $type = null;

    /** Whether this failure's own message names a path on the Factory host. */
    public bool $namesHostPath = false;

    /** The workspace this failed in, when the failure concerns one. */
    public ?string $workspaceId = null;

    /** The development container this failed in, when one was established. */
    public ?string $containerId = null;

    /** The distribution target in play, when one had been determined. */
    public ?string $target = null;

    /** The OpenCode version in play. */
    public ?string $version = null;

    /**
     * Which part of runtime distribution this failure happened in.
     *
     * A coarse label — "configuration", "platform", "acquisition",
     * "installation", "verification" — for a caller that reports stages. Set
     * once, by whichever operation was in progress, and never overwritten.
     */
    public ?string $phase = null;

    /** Record which workspace and container the failure concerns. */
    public function inWorkspace(string $workspaceId, ?string $containerId = null): self
    {
        $this->workspaceId = $workspaceId;
        $this->containerId = $containerId;

        return $this;
    }

    /** Record the release and distribution target the failure concerns. */
    public function forRelease(?string $version, ?string $target = null): self
    {
        $this->version ??= $version;
        $this->target ??= $target;

        return $this;
    }

    /** Record which part of distribution was in progress, unless one is known. */
    public function during(string $phase): self
    {
        $this->phase ??= $phase;

        return $this;
    }

    private static function because(string $type, string $message): self
    {
        $exception = new self($message);
        $exception->type = $type;

        return $exception;
    }

    /** The same, for a message that names a path on the Factory host. */
    private static function becauseOfAHostPath(string $type, string $message): self
    {
        $exception = self::because($type, $message);
        $exception->namesHostPath = true;

        return $exception;
    }

    /*
    |--------------------------------------------------------------------------
    | Approved release configuration
    |--------------------------------------------------------------------------
    */

    public static function unapprovedVersion(string $version): self
    {
        return self::because('unapproved_version', sprintf(
            'No OpenCode release [%s] is approved in "factory.opencode.releases", so nothing was downloaded. Approving '
                .'a release is a deliberate administrative act: verify its SHA256SUMS and provenance, add its artifacts '
                .'and digests to the configuration, and only then set FACTORY_OPENCODE_VERSION to it.',
            $version,
        ));
    }

    public static function invalidVersion(string $version): self
    {
        return self::because('invalid_version', sprintf(
            'The configured OpenCode version [%s] is not an exact release version. An exact version is required: there '
                .'is no "latest" selector and no version range.',
            $version,
        ));
    }

    public static function missingIntegrityInformation(string $version, string $target): self
    {
        return self::because('missing_integrity_information', sprintf(
            'The approved OpenCode release %s has no approved artifact for the distribution target [%s], or none with a '
                .'SHA-256 digest. An artifact is never downloaded without the digest it must match.',
            $version,
            $target,
        ));
    }

    public static function invalidIntegrityInformation(string $version, string $target): self
    {
        return self::because('invalid_integrity_information', sprintf(
            'The approved artifact for OpenCode %s on [%s] is not configured usably: it must name one archive file and '
                .'one 64-character SHA-256 digest, both administrator-supplied.',
            $version,
            $target,
        ));
    }

    public static function unapprovedSource(string $version, string $target): self
    {
        return self::because('unapproved_source', sprintf(
            'The download location configured for OpenCode %s on [%s] is not one of the approved distribution sources in '
                .'"factory.opencode.sources", so nothing was requested.',
            $version,
            $target,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Distribution targets and container platforms
    |--------------------------------------------------------------------------
    */

    public static function unsupportedTarget(string $target): self
    {
        return self::because('unsupported_target', sprintf(
            'There is no OpenCode distribution target [%s]. The supported targets are: %s.',
            $target,
            implode(', ', DistributionTarget::supported()),
        ));
    }

    public static function platformNotDetermined(string $because): self
    {
        return self::because('platform_not_determined', sprintf(
            'The prepared container\'s executable compatibility could not be determined: %s. The correct executable is '
                .'chosen from the container\'s own platform, never from the Factory host\'s.',
            $because,
        ));
    }

    public static function unsupportedPlatform(string $os, string $architecture): self
    {
        return self::because('unsupported_platform', sprintf(
            'The prepared container reports %s on %s, for which no OpenCode 2 executable is approved. Linux on x86-64 or '
                .'ARM64 is required; nothing was installed and no substitute runtime was used.',
            $os,
            $architecture,
        ));
    }

    public static function unsupportedCpu(): self
    {
        return self::because('unsupported_cpu',
            'The prepared container\'s x86-64 CPU reports neither SSE4.2 nor POPCNT, which every OpenCode 2 x86-64 '
                .'executable requires — including the baseline build. Nothing was installed.'
        );
    }

    public static function missingRuntimeDependency(string $dependency): self
    {
        return self::because('missing_runtime_dependency', sprintf(
            'The prepared container is a musl environment without %s, which the musl OpenCode 2 executable needs in '
                .'order to load. Install it through the repository\'s own Dev Container definition — the Factory does '
                .'not add system libraries to a repository\'s development environment.',
            $dependency,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Host artifact acquisition
    |--------------------------------------------------------------------------
    */

    public static function cacheNotUsable(string $because): self
    {
        return self::becauseOfAHostPath('cache_not_usable', sprintf(
            'The OpenCode artifact cache could not be used: %s. It is the Factory\'s own directory under its storage '
                .'path; check FACTORY_OPENCODE_CACHE, its owner and its mode.',
            $because,
        ));
    }

    public static function insufficientSpace(string $path, float $required, float $available): self
    {
        return self::becauseOfAHostPath('insufficient_space', sprintf(
            'There is not enough space at [%s] for the OpenCode artifact: about %d MiB is needed and %d MiB is '
                .'available. Nothing was downloaded.',
            $path,
            (int) round($required / 1048576),
            (int) round($available / 1048576),
        ));
    }

    public static function downloadFailed(string $asset, string $because): self
    {
        return self::because('download_failed', sprintf(
            'The OpenCode artifact [%s] could not be downloaded: %s. Nothing incomplete was published into the cache '
                .'and nothing was retried.',
            $asset,
            $because,
        ));
    }

    public static function archiveDigestMismatch(string $asset, string $expected, string $actual): self
    {
        return self::because('archive_digest_mismatch', sprintf(
            'The downloaded OpenCode artifact [%s] has SHA-256 %s, not the approved %s, so it was discarded. A digest '
                .'mismatch is never retried and never accepted: either the download is corrupt, or the content at that '
                .'location is not what was approved.',
            $asset,
            $actual,
            $expected,
        ));
    }

    public static function unsafeArchive(string $asset, string $because): self
    {
        return self::because('unsafe_archive', sprintf(
            'The OpenCode artifact [%s] was refused during extraction: %s. The release archive must contain exactly one '
                .'regular file — the executable — and nothing was written outside the cache.',
            $asset,
            $because,
        ));
    }

    public static function extractionFailed(string $asset, string $because): self
    {
        return self::because('extraction_failed', sprintf(
            'The OpenCode executable could not be extracted from [%s]: %s. The partially extracted file was removed.',
            $asset,
            $because,
        ));
    }

    public static function cacheBusy(string $version, string $target): self
    {
        return self::because('cache_busy', sprintf(
            'Another process on this host is already obtaining OpenCode %s for [%s], and this one would not wait any '
                .'longer. Nothing partial is ever visible in the cache; try again once that one has finished.',
            $version,
            $target,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | The target workspace and container
    |--------------------------------------------------------------------------
    */

    public static function noPreparedEnvironment(string $request): self
    {
        return self::because('no_prepared_environment', sprintf(
            'Factory Request [%s] has no prepared development environment to install a runtime into. The Factory does '
                .'not create one for this: prepare the request\'s workspace first, and nothing here rebuilds or '
                .'reprovisions a repository.',
            $request,
        ));
    }

    public static function invalidWorkspaceIdentity(string $because): self
    {
        return self::because('invalid_workspace_identity', sprintf(
            'The recorded prepared environment is not usable as an installation target: %s. Installation is addressed '
                .'through the Factory\'s own persisted workspace identity; container identifiers and host paths are '
                .'never accepted from a caller.',
            $because,
        ));
    }

    public static function unsupportedDevelopmentUser(string $because): self
    {
        return self::because('unsupported_development_user', sprintf(
            'The prepared environment\'s development user could not be used: %s. OpenCode is installed as root and run '
                .'as the repository\'s existing development user, and never the other way round.',
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Container installation
    |--------------------------------------------------------------------------
    */

    public static function unsafeInstallationPath(string $path, string $because): self
    {
        return self::because('unsafe_installation_path', sprintf(
            'The installation location [%s] inside the prepared container was refused: %s. Privileged installation '
                .'never follows a path something in the container has redirected.',
            $path,
            $because,
        ));
    }

    public static function installationFailed(string $because): self
    {
        return self::because('installation_failed', sprintf(
            'The OpenCode executable could not be installed into the prepared container: %s. The workspace, its '
                .'checkout and its environment are untouched, and nothing was repaired or retried.',
            $because,
        ));
    }

    public static function unexpectedInstallation(string $path): self
    {
        return self::because('unexpected_installation', sprintf(
            'Something already exists at [%s] inside the prepared container that this Factory did not install — no '
                .'installation of it is recorded for this environment. It was left exactly as it is: an unrecorded '
                .'runtime is never overwritten, repaired or adopted.',
            $path,
        ));
    }

    public static function installationMissing(string $path): self
    {
        return self::because('installation_missing', sprintf(
            'This workspace records an OpenCode installation at [%s], but the prepared container has no executable '
                .'there. A manifest is not proof that an executable exists; nothing was reinstalled.',
            $path,
        ));
    }

    public static function installationInconsistent(string $because): self
    {
        return self::because('installation_inconsistent', sprintf(
            'The recorded OpenCode installation does not describe what is in the prepared container: %s. It was left '
                .'exactly as it is — inconsistent installations are reported, never silently repaired or replaced.',
            $because,
        ));
    }

    public static function executableDigestMismatch(string $expected, string $actual): self
    {
        return self::because('executable_digest_mismatch', sprintf(
            'The installed OpenCode executable has SHA-256 %s, not the %s recorded for this workspace. The runtime has '
                .'been replaced or modified since it was installed. It was left in place for inspection.',
            $actual,
            $expected,
        ));
    }

    public static function versionMismatch(string $expected, string $reported): self
    {
        return self::because('version_mismatch', sprintf(
            'The installed executable reports version [%s], not the expected [%s]. The runtime in the container is not '
                .'the approved release, and nothing was replaced.',
            $reported,
            $expected,
        ));
    }

    public static function pinnedToAnotherVersion(string $installed, string $approved): self
    {
        return self::because('pinned_to_another_version', sprintf(
            'This workspace already has OpenCode %s installed, and the approved version is now %s. The installed '
                .'version was kept: a workspace\'s runtime is pinned, because its native session data may depend on it, '
                .'and upgrading an existing workspace is not something this Factory does implicitly.',
            $installed,
            $approved,
        ));
    }

    public static function runtimeExecutionFailed(string $because): self
    {
        return self::because('runtime_execution_failed', sprintf(
            'The installed OpenCode executable could not be run as the development user: %s. The executable is in place '
                .'and was not removed; no model was invoked and no server was started.',
            $because,
        ));
    }

    public static function strayService(): self
    {
        return self::because('stray_service',
            'An OpenCode process is running inside the prepared container after version verification. Verification '
                .'starts no server, so something else did: no OpenCode daemon, server or background service may outlive '
                .'it. Stop it before using this environment.'
        );
    }

    public static function installationBusy(string $workspaceId): self
    {
        return self::because('installation_busy', sprintf(
            'Another process is already installing or inspecting the OpenCode runtime of workspace [%s]. Nothing was '
                .'changed; concurrent installations into one workspace are refused rather than interleaved.',
            $workspaceId,
        ));
    }

    public static function manifestNotWritable(string $because): self
    {
        return self::becauseOfAHostPath('manifest_not_writable', sprintf(
            'The OpenCode installation record could not be written beside the workspace: %s. The executable is '
                .'installed in the container, but the Factory cannot say which runtime that workspace has.',
            $because,
        ));
    }

    public static function manifestNotReadable(string $because): self
    {
        return self::becauseOfAHostPath('manifest_not_readable', sprintf(
            'The OpenCode installation record beside the workspace could not be read: %s. It was not rewritten.',
            $because,
        ));
    }
}
