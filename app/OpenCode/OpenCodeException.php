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

    public static function installationNotApproved(string $asset, string $expected, string $recorded): self
    {
        return self::because('installation_not_approved', sprintf(
            'This workspace\'s OpenCode installation was made from a release artifact that is no longer the approved '
                .'one: [%s] is approved with archive SHA-256 %s, and the installation records %s. The version is '
                .'unchanged, so this is not a pinned older version — it is an artifact whose approval has changed. '
                .'Nothing was replaced, reinstalled or repaired; resolve it deliberately.',
            $asset,
            $expected,
            $recorded,
        ));
    }

    public static function runtimeStateUnknown(string $because): self
    {
        return self::because('runtime_state_unknown', sprintf(
            'Whether an OpenCode process is running inside the prepared container could not be established: %s. The '
                .'absence of a running runtime has to be confirmed, never inferred from a probe that did not succeed, '
                .'so nothing was installed, configured or changed.',
            $because,
        ));
    }

    public static function activeRuntime(): self
    {
        return self::because('active_runtime',
            'An OpenCode process is running inside the prepared container, so its configuration was not changed. '
                .'Configuration is installed while no engineering runtime is active; stop the runtime and repeat the '
                .'operation.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Administrator-owned native configuration
    |--------------------------------------------------------------------------
    */

    public static function configurationNotFound(string $path): self
    {
        return self::becauseOfAHostPath('configuration_not_found', sprintf(
            'No administrator-owned OpenCode configuration exists at [%s]. It is read from this Factory\'s own '
                .'configuration and from nowhere else — never from a Factory Request, a repository checkout or a '
                .'command argument. Set FACTORY_OPENCODE_CONFIG to the intended document.',
            $path,
        ));
    }

    public static function configurationNotReadable(string $because): self
    {
        return self::becauseOfAHostPath('configuration_not_readable', sprintf(
            'The administrator-owned OpenCode configuration could not be read: %s. Nothing was installed into any '
                .'container.',
            $because,
        ));
    }

    public static function unsupportedConfigurationFormat(string $because): self
    {
        return self::because('unsupported_configuration_format', sprintf(
            'The administrator-owned OpenCode configuration is not in the supported format: %s. The Factory reads one '
                .'plain JSON OpenCode 2 configuration document; OpenCode 1 configuration is not supported, and JSONC '
                .'is deliberately not accepted rather than stripped with a regular expression.',
            $because,
        ));
    }

    public static function invalidConfiguration(string $because): self
    {
        return self::because('invalid_configuration', sprintf(
            'The administrator-owned OpenCode configuration is not usable: %s. It was not installed, and nothing in any '
                .'prepared container was changed.',
            $because,
        ));
    }

    public static function invalidProviderConfiguration(string $provider, string $because): self
    {
        return self::because('invalid_provider_configuration', sprintf(
            'The configured provider [%s] is not usable: %s. Providers are native OpenCode configuration; the Factory '
                .'validates them and never rewrites them.',
            $provider,
            $because,
        ));
    }

    public static function invalidAgentConfiguration(string $agent, string $because): self
    {
        return self::because('invalid_agent_configuration', sprintf(
            'The configured agent [%s] is not usable: %s.',
            $agent,
            $because,
        ));
    }

    public static function unresolvableModel(string $reference, string $where, string $because): self
    {
        return self::because('unresolvable_model', sprintf(
            'The model reference [%s] configured for %s does not resolve: %s. A model reference is '
                .'"provider/model" with an optional "#variant", and the provider and model must both be declared in '
                .'this configuration.',
            $reference,
            $where,
            $because,
        ));
    }

    public static function missingMandatoryPolicy(string $because): self
    {
        return self::because('missing_mandatory_policy', sprintf(
            'The configuration does not establish the Factory\'s mandatory restrictions: %s. Native policies are '
                .'evaluated last-match-wins with no specificity rule, so a deny that appears earlier than a broader '
                .'allow does not deny anything. Mandatory restrictions belong in "policies" and must resolve to deny.',
            $because,
        ));
    }

    public static function unapprovedProvider(string $provider): self
    {
        return self::because('unapproved_provider', sprintf(
            'The provider [%s] is not approved by this configuration\'s policies. Only providers an administrator has '
                .'explicitly allowed are available to the engineering runtime, and there is no fallback to an '
                .'unapproved provider or model.',
            $provider,
        ));
    }

    /**
     * @param  array<int, string>  $excluded
     */
    public static function inconsistentProviderSelection(array $excluded, ?string $agent): self
    {
        return self::because('inconsistent_provider_selection', sprintf(
            'The approved provider set excludes %s, which %s requires. Narrowing a selection does not narrow what the '
                .'configuration needs: the primary agent\'s own model, every reachable subagent\'s model, the default '
                .'model and the small model OpenCode uses internally for title generation all resolve through '
                .'providers, and an invocation missing one of them fails inside a model call rather than before it. '
                .'Approve those providers or change the configuration; no runtime was started.',
            implode(', ', array_map(fn (string $provider) => sprintf('[%s]', $provider), $excluded)),
            $agent === null ? 'this configuration' : sprintf('an invocation of agent [%s]', $agent),
        ));
    }

    /**
     * @param  array<int, string>  $declared
     */
    public static function unknownPrimaryAgent(string $agent, array $declared): self
    {
        return self::because('unknown_primary_agent', sprintf(
            'No primary agent [%s] is declared in the approved OpenCode configuration. The primary agents it declares '
                .'are: %s. An agent identifier is never guessed at or fallen back from, because an unrecognised one '
                .'would silently resolve to a different invocation than the one that was asked for.',
            $agent,
            $declared === [] ? 'none' : implode(', ', $declared),
        ));
    }

    public static function uncontrolledIntegration(string $kind, string $name): self
    {
        return self::because('uncontrolled_integration', sprintf(
            'The configuration declares the %s [%s] without a policy allowing it. External integrations are denied by '
                .'default and enabled only explicitly.',
            $kind === 'mcp' ? 'MCP server' : 'plugin',
            $name,
        ));
    }

    public static function permissionOrdering(string $agent, string $action, string $operation): self
    {
        return self::because('permission_ordering', sprintf(
            'Agent [%s] has "%s" permission rules that resolve to "allow" for [%s], which a Factory policy denies. '
                .'Permission rules are last-match-wins with no specificity rule: a later broad rule silently defeats an '
                .'earlier narrow one. The policy still denies the operation — the agent\'s own rules say the opposite '
                .'of what they appear to say, so the configuration was refused rather than installed.',
            $agent,
            $action,
            $operation,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Engineering credentials
    |--------------------------------------------------------------------------
    */

    public static function literalCredential(string $where, string $because): self
    {
        return self::because('literal_credential', sprintf(
            'The administrator-owned OpenCode configuration appears to contain a credential at [%s]: %s. The installed '
                .'configuration is credential-free at rest: a provider key is referred to by name as "{env:NAME}" and '
                .'its value is delivered per invocation. No value from the configuration is reported here.',
            $where,
            $because,
        ));
    }

    public static function unpermittedCredential(string $name, string $where): self
    {
        return self::because('unpermitted_credential', sprintf(
            'The configuration refers to the environment variable [%s] at [%s], which is not a permitted engineering '
                .'credential. Engineering credentials are dedicated, named FACTORY_ENGINEERING_*, and mapped in '
                .'"factory.opencode.credentials". The Factory\'s own provider keys, its application key, its intake '
                .'secret, its database credentials and its repository tokens are never available to the engineering '
                .'runtime, and that prohibition is not relaxed to accommodate a provider.',
            $name,
            $where,
        ));
    }

    public static function invalidCredentialMapping(string $name, string $because): self
    {
        return self::because('invalid_credential_mapping', sprintf(
            'The engineering credential mapping [%s] is not usable: %s. Every mapped name must begin with '
                .'FACTORY_ENGINEERING_, which is what keeps a credential mapping from naming PATH, HOME, a Docker '
                .'setting, an OPENCODE_* control variable or another Factory secret.',
            $name,
            $because,
        ));
    }

    public static function unmappedCredential(string $name): self
    {
        return self::because('unmapped_credential', sprintf(
            'The configuration needs the engineering credential [%s], and no mapping for it exists in '
                .'"factory.opencode.credentials". Adding a provider is one native configuration block and one '
                .'credential mapping; neither is inferred.',
            $name,
        ));
    }

    /**
     * @param  array<int, string>  $names
     * @param  array<string, string>  $sources
     */
    public static function missingCredentials(array $names, array $sources): self
    {
        $described = array_map(
            fn (string $name) => $name === ($sources[$name] ?? $name)
                ? $name
                : sprintf('%s (from %s)', $name, $sources[$name]),
            $names,
        );

        return self::because('missing_credentials', sprintf(
            'The selected OpenCode configuration needs engineering credentials this host does not have: %s. No model '
                .'was invoked and no server was started. Credentials belonging to providers this invocation does not '
                .'use are not required; these are.',
            implode(', ', $described),
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Installing configuration into a container
    |--------------------------------------------------------------------------
    */

    public static function runtimeNotInstalled(string $request): self
    {
        return self::because('runtime_not_installed', sprintf(
            'The prepared environment of [%s] has no OpenCode runtime installed, so there is nothing to configure. '
                .'Install one deliberately with "php artisan factory:opencode:install"; configuring a workspace never '
                .'installs a runtime behind an operator\'s back.',
            $request,
        ));
    }

    public static function unsafeConfigurationPath(string $path, string $because): self
    {
        return self::because('unsafe_configuration_path', sprintf(
            'The configuration location [%s] inside the prepared container was refused: %s. Privileged installation '
                .'never follows a path something in the container has redirected, and nothing outside the Factory\'s '
                .'own directory under /etc is read or written.',
            $path,
            $because,
        ));
    }

    public static function unmanagedConfiguration(string $path): self
    {
        return self::because('unmanaged_configuration', sprintf(
            'An OpenCode system configuration already exists at [%s] inside the prepared container that this Factory '
                .'did not install — no configuration of it is recorded for this environment. It was left exactly as it '
                .'is. Resolve it administratively; an unmanaged configuration is never overwritten, merged or adopted.',
            $path,
        ));
    }

    public static function configurationMissing(string $path): self
    {
        return self::because('configuration_missing', sprintf(
            'This workspace records an OpenCode configuration at [%s], and the prepared container has no file there. A '
                .'record is not proof that a file exists; nothing was reinstalled.',
            $path,
        ));
    }

    public static function configurationModified(string $path): self
    {
        return self::because('configuration_modified', sprintf(
            'The OpenCode system configuration at [%s] is not the one this workspace recorded: its digest has changed '
                .'since the Factory installed it. It was left in place for inspection — an unexpectedly modified '
                .'configuration is reported, never silently repaired.',
            $path,
        ));
    }

    public static function configurationInstallationFailed(string $because): self
    {
        return self::because('configuration_installation_failed', sprintf(
            'The OpenCode configuration could not be installed into the prepared container: %s. The repository '
                .'checkout, the installed runtime and any existing native session data are untouched, and nothing was '
                .'retried or repaired.',
            $because,
        ));
    }

    public static function configurationDigestMismatch(string $expected, string $actual): self
    {
        return self::because('configuration_digest_mismatch', sprintf(
            'The configuration installed into the prepared container has SHA-256 %s, not the %s that was transferred. '
                .'The installed file is not the approved configuration; it was left in place for inspection.',
            $actual,
            $expected,
        ));
    }

    public static function stateDirectoryFailed(string $because): self
    {
        return self::because('state_directory_failed', sprintf(
            'The native OpenCode state directories could not be prepared inside the container: %s. Native session data '
                .'lives outside the repository checkout and outside the development user\'s ordinary home, and no '
                .'existing session data was removed or replaced.',
            $because,
        ));
    }

    public static function configurationBusy(string $workspaceId): self
    {
        return self::because('configuration_busy', sprintf(
            'Another process is already installing or inspecting the OpenCode configuration of workspace [%s]. Nothing '
                .'was changed; concurrent configuration of one workspace is refused rather than interleaved.',
            $workspaceId,
        ));
    }

    public static function configurationRecordNotWritable(string $because): self
    {
        return self::becauseOfAHostPath('configuration_record_not_writable', sprintf(
            'The OpenCode configuration record could not be written beside the workspace: %s. The configuration may be '
                .'installed in the container, but the Factory cannot say which configuration that workspace has.',
            $because,
        ));
    }

    public static function configurationRecordNotReadable(string $because): self
    {
        return self::becauseOfAHostPath('configuration_record_not_readable', sprintf(
            'The OpenCode configuration record beside the workspace could not be read: %s. It was not rewritten.',
            $because,
        ));
    }

    public static function unsupportedCapability(string $provider, string $model, string $capability): self
    {
        return self::because('unsupported_capability', sprintf(
            'Provider [%s] declares the capability [%s] on model [%s], which OpenCode 2.7.0 does not support. It does '
                .'not refuse it either: a model with an unsupported capability makes the whole provider fail to '
                .'resolve, silently, so every model reference to it stops working and every agent using one is '
                .'dropped. The supported capabilities are: %s.',
            $provider,
            $capability,
            $model,
            implode(', ', NativeConfiguration::MODEL_CAPABILITIES),
        ));
    }

    public static function unsupportedPermissionAction(string $agent, string $action): self
    {
        return self::because('unsupported_permission_action', sprintf(
            'Agent [%s] declares the permission action [%s], which OpenCode 2.7.0 does not support. It does not refuse '
                .'it either: an agent carrying an unsupported permission action is dropped entirely, so a rule written '
                .'to restrict an agent removes it instead. The supported actions are: %s.',
            $agent,
            $action,
            implode(', ', NativeConfiguration::PERMISSION_ACTIONS),
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Server process lifecycle
    |--------------------------------------------------------------------------
    |
    | One private OpenCode server per workspace, started inside the prepared
    | container, owned by PID and terminated by signal. Every failure here is
    | written on the assumption that the opposite of "running" is not "stopped"
    | but "unknown", and that an unknown runtime is a reason to refuse rather
    | than a reason to retry.
    |
    */

    public static function configurationNotInstalled(string $workspaceId): self
    {
        return self::because('configuration_not_installed', sprintf(
            'Workspace [%s] has no verified OpenCode configuration, so no server was started. A server inherits its '
                .'providers, models, agents and policies from the installed configuration; starting one without it '
                .'would produce a runtime answerable to nothing. Install it with "factory:opencode:configure" first.',
            $workspaceId,
        ));
    }

    public static function conflictingEnvironmentName(string $name, string $because): self
    {
        return self::because('conflicting_environment_name', sprintf(
            'The environment variable [%s] cannot be delivered to the container: %s. Settings, cleared names and '
                .'secrets are three disjoint channels delivered three different ways, and which one a name travels '
                .'in decides whether its value reaches the host process table.',
            $name,
            $because,
        ));
    }

    public static function invalidServerPassword(string $because): self
    {
        return self::because('invalid_server_password', sprintf(
            'The generated OpenCode server password was refused: %s. It is generated per invocation and is never read '
                .'from configuration, an argument or the environment of the Factory host.',
            $because,
        ));
    }

    public static function serverBusy(string $workspaceId): self
    {
        return self::because('server_busy', sprintf(
            'Another process is already installing, configuring or managing the OpenCode server for workspace [%s]. '
                .'Nothing was started or stopped. One workspace is worked on by one process at a time, and waiting '
                .'behind it is not better than saying so.',
            $workspaceId,
        ));
    }

    public static function serverAlreadyRunning(string $workspaceId, string $because): self
    {
        return self::because('server_already_running', sprintf(
            'Workspace [%s] already has a Factory-owned OpenCode server: %s. Only one server per workspace is '
                .'allowed, because two servers sharing one native data directory merge their sessions under one '
                .'project. Stop the existing one before starting another.',
            $workspaceId,
            $because,
        ));
    }

    public static function serverOwnershipUnresolved(string $workspaceId, string $because): self
    {
        return self::because('server_ownership_unresolved', sprintf(
            'Workspace [%s] has an unresolved OpenCode server ownership record: %s. Nothing was started. The record '
                .'is kept exactly as it is: an unresolved record means a server may be running that the Factory '
                .'cannot positively identify, and starting a second one over it is the failure this refusal exists '
                .'to prevent. Resolve it deliberately — nothing here reclaims, restarts or redispatches anything.',
            $workspaceId,
            $because,
        ));
    }

    public static function orphanedServer(string $workspaceId, string $because): self
    {
        return self::because('orphaned_server', sprintf(
            'Workspace [%s] has an OpenCode server whose owning Factory process is gone: %s. Nothing was started and '
                .'the server was not reclaimed, restarted or terminated. An orphan is reported for a human decision; '
                .'adopting one automatically would attach an unknown amount of in-flight engineering work to a '
                .'process that never started it.',
            $workspaceId,
            $because,
        ));
    }

    public static function serverStartFailed(string $because): self
    {
        return self::because('server_start_failed', sprintf(
            'The OpenCode server did not start inside the container: %s.',
            $because,
        ));
    }

    public static function serverNotReady(string $because): self
    {
        return self::because('server_not_ready', sprintf(
            'The OpenCode server started but its local endpoint did not answer within the startup deadline: %s. The '
                .'process was cleaned up; the native session state and the prepared environment were left alone.',
            $because,
        ));
    }

    public static function serverAuthenticationRejected(string $because): self
    {
        return self::because('server_authentication_rejected', sprintf(
            'The OpenCode server rejected the Factory\'s own invocation-scoped password: %s. The password is '
                .'generated for this invocation and delivered to the process by name, so a rejection means the '
                .'endpoint that answered is not the server the Factory started.',
            $because,
        ));
    }

    public static function serverIdentityMismatch(string $because): self
    {
        return self::because('server_identity_mismatch', sprintf(
            'The OpenCode server this workspace recorded is not the process that is there: %s. Nothing was adopted '
                .'and nothing was signalled — a lifecycle that acts on a process it has not identified is how an '
                .'unrelated process gets killed.',
            $because,
        ));
    }

    public static function serverProbeUnavailable(string $because): self
    {
        return self::because('server_probe_unavailable', sprintf(
            'The OpenCode server could not be probed inside the container: %s. Without a probe a started server '
                .'cannot be distinguished from a started process, and the Factory will not report the second as the '
                .'first.',
            $because,
        ));
    }

    public static function serverNotRunning(string $workspaceId): self
    {
        return self::because('server_not_running', sprintf(
            'Workspace [%s] has no Factory-owned OpenCode server to stop. Nothing was signalled.',
            $workspaceId,
        ));
    }

    public static function serverTerminationUnconfirmed(string $workspaceId, string $because): self
    {
        return self::because('server_termination_unconfirmed', sprintf(
            'The OpenCode server for workspace [%s] could not be confirmed terminated: %s. The ownership record was '
                .'deliberately retained, so the server is still owned and no second one will start over it. An '
                .'unsuccessful probe is not evidence of absence, and recording a shutdown on the strength of one is '
                .'how a running server becomes an invisible one. The definitive boundary is releasing the '
                .'environment, which stops the container.',
            $workspaceId,
            $because,
        ));
    }

    public static function serverCleanupUnconfirmed(string $workspaceId, string $because): self
    {
        return self::because('server_cleanup_unconfirmed', sprintf(
            'The OpenCode server for workspace [%s] failed to start and the process left behind could not be '
                .'confirmed terminated: %s. The ownership record was retained with everything needed to identify '
                .'that process by hand — the container, the process id and its start time — because an unidentified '
                .'process that may be a server is not something to clean up by guessing.',
            $workspaceId,
            $because,
        ));
    }

    public static function serverRecordNotWritable(string $because): self
    {
        return self::becauseOfAHostPath('server_record_not_writable', sprintf(
            'The OpenCode server ownership record could not be written beside the workspace: %s. No server was '
                .'started: a server the Factory cannot record is a server it cannot stop.',
            $because,
        ));
    }

    public static function serverRecordNotReadable(string $because): self
    {
        return self::becauseOfAHostPath('server_record_not_readable', sprintf(
            'The OpenCode server ownership record beside the workspace could not be read: %s. It was not rewritten '
                .'and nothing was started or stopped.',
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | The API transport
    |--------------------------------------------------------------------------
    */

    public static function connectionNotEstablished(string $because): self
    {
        return self::because('connection_not_established', sprintf(
            'No authenticated connection to the OpenCode server could be established: %s. Nothing was requested.',
            $because,
        ));
    }

    public static function connectionNotSerialisable(): self
    {
        return self::because('connection_not_serialisable',
            'An OpenCode server connection cannot be serialised. It holds the invocation-scoped server password, and '
                .'anything that serialises it — a queued job payload, a cache entry, a session, a failed-job record — '
                .'would write that password somewhere with an expiry that has nothing to do with the invocation. Pass '
                .'the connection within the invocation that opened it, or start a server of your own.'
        );
    }

    public static function staleConnection(string $because): self
    {
        return self::because('stale_connection', sprintf(
            'This OpenCode server connection no longer describes a server the Factory can address: %s. Nothing was '
                .'requested, signalled or stopped. A connection is bound to one workspace, one container and one '
                .'launched process on purpose, because a retained password and a reused port are otherwise all it '
                .'takes to address the server that replaced the one this connection was opened against. There is no '
                .'reconnection and no adoption: open a connection to a server this invocation started.',
            $because,
        ));
    }

    public static function invalidTransportRequest(string $because): self
    {
        return self::because('invalid_transport_request', sprintf(
            'That OpenCode API request was refused before it was sent: %s.',
            $because,
        ));
    }

    public static function transportAuthenticationRejected(string $because): self
    {
        return self::because('transport_authentication_rejected', sprintf(
            'The OpenCode server rejected this invocation\'s authentication: %s. Nothing was retried. The password is '
                .'generated per invocation and held only in memory, so a rejection means the server being addressed '
                .'is not the server this invocation started.',
            $because,
        ));
    }

    public static function transportUnreachable(string $method, string $path, string $because): self
    {
        return self::because('transport_unreachable', sprintf(
            'The OpenCode server did not answer "%s %s" over the container transport: %s. Nothing was retried: a '
                .'retried request against a session API is a duplicated instruction, and this transport has no '
                .'automatic retries at all.',
            $method,
            $path,
            $because,
        ));
    }

    public static function transportTimedOut(string $method, string $path, int $seconds, bool $terminated): self
    {
        return self::because('transport_timed_out', sprintf(
            'The OpenCode API request "%s %s" did not complete within %d seconds. %s Nothing was retried.',
            $method,
            $path,
            $seconds,
            $terminated
                ? 'Its client inside the container was terminated, which was confirmed.'
                : 'Its client inside the container could not be confirmed terminated, so a process may still be '
                    .'holding that request open; killing a "docker exec" does not stop what it started.',
        ));
    }

    public static function transportUnavailable(string $method, string $path, bool $terminated): self
    {
        return self::because('transport_unavailable', sprintf(
            'The OpenCode API request "%s %s" could not be made at all: the command could not be run in the '
                .'development container. %s Nothing was retried, and nothing about the server\'s state is implied — a '
                .'container the Factory cannot reach is not a server that has stopped.',
            $method,
            $path,
            $terminated
                ? 'Any client it may have started was terminated, which was confirmed.'
                : 'Whether it started a client that is still running could not be established.',
        ));
    }

    public static function nativeHistoryUnreadable(string $path): self
    {
        return self::because('native_history_unreadable', sprintf(
            'The execution state the runtime persisted could not be read from "%s". Evidence reconciliation is '
                .'incomplete, and the engineering work is unaffected.',
            $path,
        ));
    }

    public static function reconciliationDeadlineReached(): self
    {
        return self::because('deadline_reached', 'Reading the execution state the runtime persisted reached its '
            .'deadline. What was read is kept and the rest is recorded as unread.');
    }

    public static function evidenceRecordUnusable(string $because): self
    {
        return self::because('evidence_record_unusable', sprintf(
            'The reconciled evidence record of this invocation cannot be written: %s. The event journal and the '
                .'engineering work are unaffected.',
            $because,
        ));
    }

    public static function eventJournalUnusable(string $because): self
    {
        return self::because('event_journal_unusable', sprintf(
            'The event journal of this invocation cannot be used: %s. The evidence is incomplete and the engineering '
                .'work is unaffected.',
            $because,
        ));
    }

    public static function streamTimedOut(string $path, int $seconds, bool $terminated): self
    {
        return self::because('stream_timed_out', sprintf(
            'The OpenCode event stream on "%s" produced nothing at all for %d seconds, and the native feed emits '
                .'heartbeats, so it is not merely quiet. %s No engineering work was cancelled and no session was '
                .'interrupted: closing a subscription says nothing about the work it was watching.',
            $path,
            $seconds,
            $terminated
                ? 'Its transport process inside the container was terminated, which was confirmed.'
                : 'Its transport process inside the container could not be confirmed terminated.',
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Engineering invocation: sessions and prompts
    |--------------------------------------------------------------------------
    */

    public static function unauthorisedModel(string $reference, string $because): self
    {
        return self::because('unauthorised_model', sprintf(
            'The model [%s] is not one this Factory authorises: %s. Authorisation comes from the administrator-owned '
                .'OpenCode configuration and from nothing else — in particular not from the running runtime, which '
                .'resolves a provider\'s entire catalogue and would otherwise make every model that provider sells '
                .'selectable without any administrative act at all. Add the model to the approved configuration, with '
                .'its prices and capabilities, if it is meant to be usable.',
            $reference,
            $because,
        ));
    }

    /** @param array<int, string> $declared */
    public static function unauthorisedModelVariant(string $reference, string $variant, array $declared): self
    {
        return self::because('unauthorised_model_variant', sprintf(
            'The variant [%s] is not declared for model [%s] in the approved OpenCode configuration, which declares %s '
                .'for it. A variant changes what a model does and what it costs, so it is authorised the same way a '
                .'model is: deliberately, by an administrator, in the document the Factory installs.',
            $variant,
            $reference,
            $declared === [] ? 'no variants at all' : '['.implode('], [', $declared).']',
        ));
    }

    public static function conflictingModelVariant(string $reference, string $embedded, string $named): self
    {
        return self::because('conflicting_model_variant', sprintf(
            'The model reference [%s] selects variant [%s] and variant [%s] was selected separately. Those are two '
                .'different requests and nothing here resolves them by precedence: name the variant once.',
            $reference,
            $embedded,
            $named,
        ));
    }

    public static function invalidSessionIdentifier(string $sessionId): self
    {
        return self::because('invalid_session_identifier', sprintf(
            'That is not a native OpenCode session identifier: [%s]. One is "ses_" followed by alphanumerics, it is '
                .'generated by the runtime, and it becomes a URL path segment the moment it is used — so anything '
                .'else is refused here rather than sent.',
            substr($sessionId, 0, 64),
        ));
    }

    public static function sessionNotCreated(string $status): self
    {
        return self::because('session_not_created', sprintf(
            'The OpenCode runtime refused to create a session, answering %s. Nothing was retried and no prompt was '
                .'submitted.',
            $status,
        ));
    }

    public static function sessionNotFound(string $sessionId, string $status): self
    {
        return self::because('session_not_found', sprintf(
            'The OpenCode runtime in this workspace does not have session [%s]: it answered %s. Sessions live in a '
                .'data directory of their own per workspace, so a session another workspace created is not visible '
                .'here and never will be. Nothing was created in its place.',
            $sessionId,
            $status,
        ));
    }

    public static function sessionNotInWorkspace(string $sessionId, string $because): self
    {
        return self::because('session_not_in_workspace', sprintf(
            'Session [%s] is not this workspace\'s: %s. It was not continued and nothing was submitted to it.',
            $sessionId,
            $because,
        ));
    }

    public static function sessionNotUnderstood(string $because): self
    {
        return self::because('session_not_understood', sprintf(
            'The OpenCode runtime\'s answer about a session could not be read: %s. The session routes are '
                .'experimental and the Factory pins one runtime version deliberately; an answer in an unexpected '
                .'shape is refused rather than guessed at.',
            $because,
        ));
    }

    public static function sessionActivityUnknown(string $status): self
    {
        return self::because('session_activity_unknown', sprintf(
            'Whether this workspace already has engineering work running could not be established: the runtime '
                .'answered %s. Nothing was submitted, because a second instruction stacked onto a session that may be '
                .'mid-tool-call is worse than a submission declined.',
            $status,
        ));
    }

    public static function sessionListUnknown(string $status): self
    {
        return self::because('session_list_unknown', sprintf(
            'The sessions this runtime holds could not be listed: it answered %s. Descendant discovery reads that '
                .'list, so an unanswered one means the session tree of an invocation is not known to be whole — which '
                .'is reported as an unestablished observation and never as "nothing is running".',
            $status,
        ));
    }

    public static function backgroundJobsUnknown(string $status): self
    {
        return self::because('background_jobs_unknown', sprintf(
            'The runtime\'s outstanding background jobs could not be listed: it answered %s. Native subagents run in '
                .'background jobs and a delegating session stops executing while they continue, so without this route '
                .'completion cannot be established at all. Nothing was concluded and nothing was stopped.',
            $status,
        ));
    }

    public static function pendingPermissionsUnknown(string $status): self
    {
        return self::because('pending_permissions_unknown', sprintf(
            'The runtime\'s pending permission requests could not be listed: it answered %s. A session awaiting a '
                .'permission reports itself as running indefinitely, so an unread permission list is the difference '
                .'between "working" and "waiting for a human" — and neither is asserted here.',
            $status,
        ));
    }

    public static function pendingFormsUnknown(string $sessionId, string $status): self
    {
        return self::because('pending_forms_unknown', sprintf(
            'The pending forms of session [%s] could not be listed: the runtime answered %s. A runtime that does not '
                .'implement the route at all answers 404 and is reported as a limitation of the observation; this is '
                .'a route that exists and would not answer, which establishes nothing either way.',
            $sessionId,
            $status,
        ));
    }

    public static function selectionNotApplied(string $agent, string $model, string $status): self
    {
        return self::because('selection_not_applied', sprintf(
            'The agent [%s] and model [%s] could not be put on this session before the prompt: the runtime answered '
                .'%s. Nothing was submitted. The pinned runtime\'s prompt body carries neither an agent nor a model '
                .'— they live on the session — so a prompt sent without this having succeeded would run on whatever '
                .'selection the previous invocation happened to leave behind.',
            $agent,
            $model,
            $status,
        ));
    }

    public static function invocationBusy(string $workspaceId): self
    {
        return self::because('invocation_busy', sprintf(
            'Another process is submitting engineering work in workspace [%s]. Only one engineering invocation per '
                .'workspace is permitted and nothing waits behind another: nothing was submitted.',
            $workspaceId,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Interruption, deadlines and containment
    |--------------------------------------------------------------------------
    */

    public static function interruptionRefused(string $sessionId, string $status): self
    {
        return self::because('interruption_refused', sprintf(
            'Session [%s] could not be interrupted: the runtime answered %s. Nothing about the rest of the tree was '
                .'concluded from that, and an un-interrupted session is a session that may still be working.',
            $sessionId,
            $status,
        ));
    }

    public static function interruptionNotUnderstood(string $sessionId, string $because): self
    {
        return self::because('interruption_not_understood', sprintf(
            'The runtime answered the interrupt route for session [%s] successfully and %s. An accepted request is '
                .'not termination in any case, so this changes what is reported rather than what is believed.',
            $sessionId,
            $because,
        ));
    }

    public static function executionHeld(string $workspaceId, string $because): self
    {
        return self::because('execution_held', sprintf(
            'Workspace [%s] is held against further engineering execution: %s. Nothing was started and nothing was submitted. The container and the '
                .'workspace were deliberately left exactly as they are, and only an administrator may resolve this '
                .'with "factory:opencode:hold <request> --release" after dealing with what it is held for.',
            $workspaceId,
            rtrim($because, '. '),
        ));
    }

    public static function holdRecordNotWritable(string $because): self
    {
        return self::becauseOfAHostPath('hold_record_not_writable', sprintf(
            'The execution hold for this workspace could not be written: %s. A hold that cannot be recorded cannot '
                .'refuse the next invocation, so the uncertainty it exists to contain would be silently lost.',
            $because,
        ));
    }

    public static function holdRecordNotReadable(string $because): self
    {
        return self::becauseOfAHostPath('hold_record_not_readable', sprintf(
            'The execution hold for this workspace could not be read: %s. It is treated as present and refusing, '
                .'because an unreadable hold is not an absent one.',
            $because,
        ));
    }

    public static function noExecutionHold(string $workspaceId): self
    {
        return self::because('no_execution_hold', sprintf(
            'Workspace [%s] is not held against engineering execution, so there is nothing to release.',
            $workspaceId,
        ));
    }

    /**
     * @param  array<int, string>  $providers
     * @param  array<int, string>  $simulated
     */
    public static function engineeringNotSimulated(array $providers, array $simulated): self
    {
        return self::because('engineering_not_simulated', sprintf(
            'This invocation could use %s, not among this installation\'s simulated providers (%s), and this command '
                .'records nothing durably, so work submitted here against a real provider could not be accounted for. Use '
                .'"factory:opencode:invoke", which accepts a real provider the administrator has authorised. Nothing '
                .'was submitted.',
            self::listed($providers),
            self::listed($simulated),
        ));
    }

    /**
     * @param  array<int, string>  $providers  What the invocation could reach without permission.
     * @param  array<int, string>  $authorised
     * @param  array<int, string>  $simulated
     */
    public static function engineeringProviderNotAuthorised(
        array $providers,
        string $agent,
        array $authorised,
        array $simulated,
    ): self {
        return self::because('engineering_provider_not_authorised', sprintf(
            'An invocation of agent [%s] could use %s, which is not authorised for real engineering work. That counts '
                .'the providers of its subagents, of the default and small models, and of anything else the approved '
                .'configuration leaves usable. Authorised real providers: %s. Simulated providers: %s. A real '
                .'provider may cost money and nothing limits what one invocation spends, so the administrator names '
                .'it in FACTORY_OPENCODE_AUTHORISED_PROVIDERS. No instruction was submitted.',
            $agent,
            self::listed($providers),
            self::listed($authorised),
            self::listed($simulated),
        ));
    }

    /** @param  array<int, string>  $providers */
    private static function listed(array $providers): string
    {
        return $providers === [] ? 'none are configured' : '['.implode('], [', $providers).']';
    }

    public static function invalidMessageIdentifier(string $messageId): self
    {
        return self::because('invalid_message_identifier', sprintf(
            'That is not a native OpenCode message identifier: [%s]. One is "msg_" followed by alphanumerics — the '
                .'pinned runtime refuses a bare ULID, a UUID, an empty string and anything carrying a dash or a '
                .'space with 400 — and it is written into a request body rather than discovered, so anything else is '
                .'refused here rather than submitted.',
            substr($messageId, 0, 64),
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Durable engineering invocation
    |--------------------------------------------------------------------------
    */

    public static function invocationUnresolved(string $workspaceId, string $invocationId, string $because): self
    {
        return self::because('invocation_unresolved', sprintf(
            'Workspace [%s] already has engineering invocation [%s], and it has not been resolved: %s. Only one '
                .'engineering invocation per workspace is permitted, and an unresolved one is not finished — it is '
                .'unaccounted for. Nothing was installed, started, submitted or recovered: resuming, retrying or '
                .'redispatching somebody else\'s invocation is exactly what must not happen automatically.',
            $workspaceId,
            $invocationId,
            $because,
        ))->inWorkspace($workspaceId);
    }

    public static function workspaceOwnedByStrategy(string $workspaceId, string $requestId): self
    {
        return self::because('workspace_owned_by_strategy', sprintf(
            'Workspace [%s] belongs to the strategy execution of Factory Request [%s], which has no recorded outcome. '
                .'It owns the workspace between its invocations as well as during them. Nothing was installed, '
                .'started, stopped or submitted. If the process executing it is gone, establish so and record the '
                .'request as interrupted first.',
            $workspaceId,
            $requestId,
        ))->inWorkspace($workspaceId);
    }

    public static function strategyExecutionNotCurrent(string $workspaceId): self
    {
        return self::because('strategy_execution_not_current', sprintf(
            'The strategy execution asking for engineering work in workspace [%s] does not own it, or no longer does. '
                .'Nothing was started and nothing was submitted.',
            $workspaceId,
        ))->inWorkspace($workspaceId);
    }

    public static function strategyAdmissionOvertaken(string $workspaceId): self
    {
        return self::because('strategy_admission_overtaken', sprintf(
            'Another engineering invocation was admitted in workspace [%s] while this one was being checked. Nothing '
                .'was started and nothing was submitted.',
            $workspaceId,
        ))->inWorkspace($workspaceId);
    }

    public static function invocationNotRecorded(string $workspaceId, string $because): self
    {
        return self::because('invocation_not_recorded', sprintf(
            'The durable engineering invocation record for workspace [%s] could not be written: %s. Nothing was '
                .'started and no prompt was submitted — an invocation the Factory cannot record is an invocation it '
                .'could not afterwards account for, which is the one thing this record exists to prevent.',
            $workspaceId,
            $because,
        ))->inWorkspace($workspaceId);
    }

    public static function invocationNotResolvable(string $invocationId, string $because): self
    {
        return self::because('invocation_not_resolvable', sprintf(
            'Engineering invocation [%s] cannot be resolved by hand: %s. Nothing was changed.',
            $invocationId,
            $because,
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | Publishing
    |--------------------------------------------------------------------------
    */

    public static function publishingNotAuthorised(string $because): self
    {
        return self::because('publishing_not_authorised', sprintf(
            'This invocation was not authorised to publish: %s. No repository credential was delivered, nothing was '
                .'started and nothing was published.',
            rtrim($because, '.'),
        ));
    }

    /** @param  array<int, string>  $missing */
    public static function publishingPrerequisitesMissing(array $missing): self
    {
        return self::because('publishing_prerequisites_missing', sprintf(
            'This invocation was authorised to publish and its development environment cannot: it is missing %s. '
                .'Nothing was installed to change that, because what the environment contains is for the repository\'s '
                .'own Dev Container definition to say. No repository credential was delivered and no prompt was '
                .'submitted.',
            implode(', ', $missing),
        ));
    }
}
