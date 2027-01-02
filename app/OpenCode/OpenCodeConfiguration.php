<?php

namespace App\OpenCode;

use App\Execution\WorkspaceOwnership;
use App\Workspaces\CommandResult;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;
use Illuminate\Contracts\Process\InvokedProcess;
use Throwable;

/**
 * The Factory's OpenCode 2 configuration and credential management.
 *
 * One component, with one job: take the administrator's own native OpenCode
 * configuration, prove it says what the Factory requires it to say, put it
 * where a repository cannot lift it, give the runtime somewhere of its own to
 * keep native session state, and construct — for one authorised invocation —
 * an environment carrying exactly the engineering credentials that invocation
 * can reach and nothing else.
 *
 * What is deliberately absent is as much of the design as what is here. There
 * is no configuration provider interface, no provider registry, no model
 * registry, no agent abstraction, no configuration inheritance and no
 * database-managed anything. OpenCode already has a configuration system;
 * adding a provider is a block of native configuration and one credential
 * mapping, and this file does not change.
 *
 * Five rules shape the implementation:
 *
 * - **Authority comes from the system location.** The feasibility study
 *   demonstrated that a repository-local "opencode.json" can lift policies
 *   delivered through OPENCODE_CONFIG_CONTENT, and cannot lift the same
 *   policies delivered as /etc/opencode/opencode.json. So the file goes there,
 *   root-owned, and OPENCODE_DISABLE_PROJECT_CONFIG is set as defence in
 *   depth rather than as the mechanism.
 * - **The configuration is credential-free at rest.** Validation refuses a
 *   document containing a literal credential or referring to a variable that
 *   is not a dedicated engineering credential, so the installed file, the
 *   snapshot beside the workspace and the fingerprint cannot contain one.
 * - **Nothing is repaired.** An unmanaged configuration, a modified one, a
 *   record without a file or a file without a record is reported and left
 *   exactly as it is.
 * - **Identity comes from the Factory.** The container is the one the
 *   workspace recorded, re-confirmed with Docker; the configuration path is
 *   administrator-owned and never arrives from a request, a repository or a
 *   command argument.
 * - **This is not a sandbox.** Root ownership stops the development user from
 *   editing the file by accident, not from using sudo; configuration
 *   constrains a cooperating agent's own tool use, and the container is the
 *   containment boundary.
 */
class OpenCodeConfiguration
{
    /** Where the Factory's workspace-side OpenCode metadata lives, beside the checkout. */
    private const DIRECTORY = 'opencode';

    /** The workspace's configuration record. */
    private const RECORD = 'configuration.json';

    /** The credential-free snapshot of what was installed. */
    private const SNAPSHOT = 'opencode.json';

    /** Every name an engineering credential mapping must begin with. */
    public const CREDENTIAL_PREFIX = 'FACTORY_ENGINEERING_';

    /** The native state directories one workspace's runtime gets. */
    public const STATE_DIRECTORIES = ['home', 'config', 'data', 'cache', 'state'];

    /**
     * Non-secret runtime settings every Factory-managed invocation runs with.
     *
     * HOME and the XDG directories are pointed at the Factory's own state root
     * so native session data never lands in the repository checkout or in the
     * development user's ordinary home. The rest are switches: no self-update
     * (the executable is root-owned anyway), no repository-controlled runtime
     * configuration, no model-catalogue fetch at startup, and no free-model
     * tier — the built-in "opencode" provider is denied by policy, and this
     * keeps it from being reached for at all.
     */
    private const SETTINGS = [
        'OPENCODE_DISABLE_AUTOUPDATE' => '1',
        'OPENCODE_DISABLE_PROJECT_CONFIG' => '1',
        'OPENCODE_DISABLE_MODELS_FETCH' => '1',
        'OPENCODE_DISABLE_FREE_MODELS' => '1',
    ];

    /**
     * Variables the container may already have, delivered empty instead.
     *
     * "docker exec" inherits the container's environment, so an ambient
     * OPENCODE_CONFIG, an ambient provider key or an ambient GitHub token
     * would otherwise reach the runtime. Each of these is overridden with an
     * empty value that is hard-coded, never read from the Factory host, so
     * neutralising a name can never forward one.
     *
     * Every way the container could already be authenticated to a remote is
     * here too. An engineering runtime gets no remote authentication unless a
     * {@see PublishingGrant} gives it one, and then only that one.
     */
    private const CLEARED = [
        // Native configuration discovery and storage.
        'OPENCODE_CONFIG',
        'OPENCODE_CONFIG_CONTENT',
        'OPENCODE_CLI_CONFIG_CONTENT',
        'OPENCODE_CONFIG_DIR',
        'OPENCODE_DB',
        'OPENCODE_MODELS_URL',
        'OPENCODE_MODELS_PATH',
        'OPENCODE_FLAGS',
        'OPENCODE_ROUTE',
        'OPENCODE_SIMULATE',
        'OPENCODE_TEST_HOME',
        'OPENCODE_SESSION_ID',
        'OPENCODE_WORKTREE_BASE',
        'OPENCODE_WORKTREE_PATH',
        // Native authentication, which the server lifecycle supplies itself.
        'OPENCODE_API_KEY',
        'OPENCODE_PASSWORD',
        'OPENCODE_SERVER_PASSWORD',
        // Ambient provider credentials.
        'ANTHROPIC_API_KEY',
        'ANTHROPIC_AUTH_TOKEN',
        'OPENAI_API_KEY',
        'OPENAI_BASE_URL',
        'OPENROUTER_API_KEY',
        'DEEPSEEK_API_KEY',
        'GEMINI_API_KEY',
        'GOOGLE_API_KEY',
        'GOOGLE_GENERATIVE_AI_API_KEY',
        'GROQ_API_KEY',
        'MISTRAL_API_KEY',
        'XAI_API_KEY',
        'TOGETHER_API_KEY',
        'FIREWORKS_API_KEY',
        'CEREBRAS_API_KEY',
        'AZURE_API_KEY',
        'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY',
        'AWS_SESSION_TOKEN',
        // Ambient GitHub authentication.
        'GH_TOKEN',
        'GITHUB_TOKEN',
        'GH_ENTERPRISE_TOKEN',
        'GITHUB_ENTERPRISE_TOKEN',
        'GH_CONFIG_DIR',
        'GIT_ASKPASS',
        'SSH_ASKPASS',
        'SSH_AUTH_SOCK',
        PublishingGrant::TOKEN,
    ];

    public function __construct(
        private readonly OpenCodeInstallation $installation,
        private readonly DevContainers $containers,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | The administrator-owned configuration
    |--------------------------------------------------------------------------
    */

    /**
     * Read and validate the approved native configuration.
     *
     * Host-side and read-only: it opens one administrator-owned file, checks
     * it, and touches no container. Everything that installs or inspects a
     * configuration goes through it first, so an invalid document is never
     * transferred anywhere.
     *
     * For an invocation authorised to publish it is the same document with that
     * invocation's own exceptions added, which is a different configuration
     * with a different digest.
     *
     * @param  string|null  $agent  The agent a grant is for.
     *
     * @throws OpenCodeException
     */
    public function approved(?PublishingGrant $publishing = null, ?string $agent = null): NativeConfiguration
    {
        $path = $this->configurationPath();

        if (! is_file($path)) {
            throw OpenCodeException::configurationNotFound($path)->during('configuration');
        }

        if (str_ends_with($path, '.jsonc')) {
            throw OpenCodeException::unsupportedConfigurationFormat(
                'it is a JSONC document, and the Factory reads plain JSON'
            )->during('configuration');
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw OpenCodeException::configurationNotReadable(sprintf('[%s] could not be opened', $path))
                ->during('configuration');
        }

        $document = json_decode($contents, true);

        if (! is_array($document)) {
            throw OpenCodeException::configurationNotReadable(sprintf(
                '[%s] is not readable as JSON. OpenCode also accepts JSONC; the Factory does not, because stripping '
                    .'comments with a regular expression is unreliable and a parser dependency for an optional syntax '
                    .'is not worth taking.',
                $path,
            ))->during('configuration');
        }

        try {
            $mappings = $this->credentialMappings();
            $approved = NativeConfiguration::validated($document, $mappings, $path);

            return $publishing === null ? $approved : $approved->permittingPublishing($publishing, (string) $agent, $mappings);
        } catch (OpenCodeException $e) {
            throw $e->during('configuration');
        }
    }

    /**
     * The administrator-controlled engineering credential mappings, validated.
     *
     * Credential name inside the container => host variable its value is read
     * from. The prefix requirement is the whole of the safety argument, and it
     * applies to *both* halves: a name that must begin with
     * FACTORY_ENGINEERING_ cannot be PATH, HOME, an XDG path, a Docker
     * setting, an OPENCODE_* control variable, the application key, the intake
     * token, a database credential or one of the dev container tooling's
     * permanently prohibited names.
     *
     * Requiring it of the *source* as well is what makes that an isolation
     * boundary rather than a naming convention. A mapping is two names, and
     * constraining only the destination left the host side open: a mapping of
     * FACTORY_ENGINEERING_DEEPSEEK_API_KEY => APP_KEY would have forwarded this
     * Factory's own application key into an engineering runtime under a name
     * that looks like a provider credential. Engineering secrets live in their
     * own namespace on the host too, so an operator whose secret store uses
     * different names renames within FACTORY_ENGINEERING_* and nothing else is
     * reachable from here. The dev container tooling's own prohibited-name
     * list is unchanged and still removes those names from every subprocess
     * environment; this keeps a mapping from ever having to be caught by it.
     *
     * @return array<string, string>
     *
     * @throws OpenCodeException
     */
    public function credentialMappings(): array
    {
        $mappings = [];

        foreach ((array) config('factory.opencode.credentials', []) as $name => $source) {
            $name = (string) $name;

            if (! str_starts_with($name, self::CREDENTIAL_PREFIX)) {
                throw OpenCodeException::invalidCredentialMapping($name, 'it is not a dedicated engineering credential name');
            }

            if (preg_match('/^[A-Z][A-Z0-9_]*$/', $name) !== 1) {
                throw OpenCodeException::invalidCredentialMapping($name, 'it is not a usable environment variable name');
            }

            if (in_array($name, self::CLEARED, true) || array_key_exists($name, self::SETTINGS)) {
                throw OpenCodeException::invalidCredentialMapping($name, 'it names a runtime control variable');
            }

            if (! is_string($source) || preg_match('/^[A-Z][A-Z0-9_]*$/', $source) !== 1) {
                throw OpenCodeException::invalidCredentialMapping($name, 'it names no usable host variable to read from');
            }

            if (! str_starts_with($source, self::CREDENTIAL_PREFIX)) {
                throw OpenCodeException::invalidCredentialMapping($name, sprintf(
                    'it reads from the host variable [%s], which is not a dedicated engineering credential', $source,
                ));
            }

            $mappings[$name] = $source;
        }

        return $mappings;
    }

    /*
    |--------------------------------------------------------------------------
    | Credentials and the invocation environment
    |--------------------------------------------------------------------------
    */

    /**
     * The engineering credentials one authorised invocation needs.
     *
     * @param  string|null  $agent  The selected primary agent, or null for every declared agent.
     * @param  array<int, string>|null  $providers  An explicit administrator-approved provider set.
     *
     * @throws OpenCodeException
     */
    public function credentialsFor(
        ?string $agent = null,
        ?array $providers = null,
        ?NativeConfiguration $configuration = null,
    ): EngineeringCredentials {
        $configuration ??= $this->approved();

        return EngineeringCredentials::resolve($configuration, $this->credentialMappings(), $agent, $providers);
    }

    /**
     * Every value delivered to one running server that must never be recorded.
     *
     * A field allowlist is what keeps credentials out of evidence. This is the
     * second lock, for a runtime or a model that puts one where an identifier
     * belongs.
     *
     * @return array<int, string>
     */
    public function deliveredSecrets(ServerConnection $connection): array
    {
        $secrets = $connection->secrets();

        try {
            $secrets = [...$secrets, ...array_values($this->credentialsFor()->variables())];
        } catch (Throwable) {
            // A configuration that names a credential nobody mapped was
            // refused long before a server existed.
        }

        return array_values(array_filter($secrets, fn (string $secret) => $secret !== ''));
    }

    /**
     * The invocation-scoped environment a future OpenCode server will start
     * with.
     *
     * Complete by construction: the isolated state locations, the switches,
     * the ambient variables that are neutralised, and exactly the engineering
     * credentials the selected configuration can reach. Missing credentials
     * fail here — before a server exists and long before a model executes.
     *
     * @param  array<int, string>|null  $providers  An explicit administrator-approved provider set.
     *
     * @throws OpenCodeException
     */
    public function environmentFor(
        ?string $agent = null,
        ?array $providers = null,
        ?NativeConfiguration $configuration = null,
    ): InvocationEnvironment {
        $configuration ??= $this->approved();

        $credentials = $this->credentialsFor($agent, $providers, $configuration);
        $credentials->requireComplete();

        return new InvocationEnvironment(
            settings: $this->runtimeSettings() + $this->commitIdentity(),
            cleared: self::CLEARED,
            credentials: $credentials,
            state: $this->stateDirectories(),
        );
    }

    /**
     * The environment an API transport command runs with.
     *
     * The same isolation as an engineering invocation — the native state
     * locations, the switches, the ambient names neutralised — and
     * deliberately **no provider credentials at all**. A transport command
     * talks to a server that is already running and authenticates with that
     * server's own password; the provider keys live in the server process and
     * have no business being copied into every short-lived client the Factory
     * starts beside it.
     *
     * The state locations still matter, and are not optional: the native
     * client reads its own HOME and XDG directories, so a client started
     * without them would write into the development user's real home and read
     * whatever configuration is there.
     *
     * @throws OpenCodeException
     */
    public function transportEnvironment(string $password): InvocationEnvironment
    {
        return (new InvocationEnvironment(
            settings: $this->runtimeSettings(),
            cleared: self::CLEARED,
            credentials: EngineeringCredentials::none(),
            state: $this->stateDirectories(),
        ))->withServerPassword($password);
    }

    /**
     * Start one long-running command inside a prepared container with an
     * invocation-scoped environment, and return the running process.
     *
     * The streaming counterpart of executeWithEnvironment(), with the same
     * three delivery channels and the same refusal to let a name be delivered
     * by two of them. It imposes no timeout: a stream has no natural length,
     * and the caller is the only thing that knows what it is waiting for.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $settings  Extra non-secret values, delivered inline.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function streamWithEnvironment(
        PreparedWorkspace $prepared,
        array $command,
        InvocationEnvironment $environment,
        array $settings = [],
    ): InvokedProcess {
        $secrets = $this->disjointSecrets($environment, $settings);

        return $this->containers->streamAsDevelopmentUser(
            $prepared,
            $command,
            environment: $secrets,
            cleared: $environment->cleared,
            settings: array_merge($environment->settings, $settings),
        );
    }

    /**
     * The secrets one command will be given, having established that no name
     * is delivered by more than one channel.
     *
     * @param  array<string, string>  $settings
     * @return array<string, string>
     *
     * @throws OpenCodeException
     */
    private function disjointSecrets(InvocationEnvironment $environment, array $settings): array
    {
        $secrets = $environment->secrets();

        foreach (array_keys($settings) as $name) {
            if (array_key_exists($name, $environment->settings)
                || array_key_exists($name, $secrets)
                || in_array($name, $environment->cleared, true)) {
                throw OpenCodeException::conflictingEnvironmentName(
                    (string) $name,
                    'it is already delivered by another channel, and a name may only be delivered once'
                );
            }
        }

        return $secrets;
    }

    /**
     * Run one short command inside a prepared container with an
     * invocation-scoped engineering environment.
     *
     * This is the delivery capability the server lifecycle milestone needs,
     * exercised here against short-lived commands rather than a long-lived
     * server process. Values travel in the Docker client's own environment and
     * are named — never written — on the command line, which is the form the
     * feasibility study measured: "docker exec --env NAME" keeps the value out
     * of the host process table, and "--env NAME=value" does not.
     *
     * Additional settings may be supplied for one invocation — the server
     * lifecycle's launch marker is the only current caller — and they are
     * merged rather than substituted, so a caller cannot displace the
     * isolation settings by passing its own. A name that is already a runtime
     * setting, a cleared name or a credential is refused outright: the three
     * channels are disjoint by construction and nothing may quietly move a
     * name between them.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $settings  Extra non-secret values, delivered inline.
     * @param  string|null  $input  Written to the command's standard input, so it is in no argument list.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function executeWithEnvironment(
        PreparedWorkspace $prepared,
        array $command,
        InvocationEnvironment $environment,
        ?int $timeout = null,
        array $settings = [],
        ?string $input = null,
    ): CommandResult {
        $secrets = $this->disjointSecrets($environment, $settings);

        return $this->containers->executeAsDevelopmentUser(
            $prepared,
            $command,
            environment: $secrets,
            timeout: $timeout ?? $this->timeout(),
            cleared: $environment->cleared,
            settings: array_merge($environment->settings, $settings),
            input: $input,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Installing the configuration
    |--------------------------------------------------------------------------
    */

    /**
     * Install the approved configuration into one prepared environment.
     *
     * Idempotent: an environment whose system configuration is already the
     * approved one, recorded for this container and still hashing to what was
     * recorded, gets its existing configuration back — nothing is transferred,
     * no native state is recreated and no session data is touched. An
     * administrator who has deliberately changed the approved baseline gets
     * the new one installed, because Factory ownership of that file has
     * already been established.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function configure(
        PreparedWorkspace $prepared,
        ?PublishingGrant $publishing = null,
        ?string $agent = null,
    ): RuntimeConfiguration {
        $configuration = $this->approved($publishing, $agent);

        try {
            $this->containers->confirmPreparedContainer($prepared);

            $runtime = $this->installation->inspect($prepared);

            if ($runtime === null) {
                throw OpenCodeException::runtimeNotInstalled($prepared->workspaceId());
            }

            return WorkspaceLock::hold(
                dirname($this->recordPath($prepared)),
                fn () => OpenCodeException::configurationBusy($prepared->workspaceId()),
                function () use ($prepared, $configuration, $runtime): RuntimeConfiguration {
                    WorkspaceOwnership::refuse($prepared);
                    $this->installation->confirmNoRuntimeRunning($prepared);

                    $existing = $this->established($prepared, $runtime, $configuration);

                    if ($existing !== null) {
                        return $existing;
                    }

                    return $this->place($prepared, $runtime, $configuration);
                },
            );
        } catch (OpenCodeException $e) {
            throw $e
                ->during('configuration')
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * What configuration one prepared environment has, verified, or null when
     * it has none.
     *
     * Read-only in the strict sense: it transfers nothing, creates no state
     * directory, repairs nothing, starts no server and invokes no model. It
     * reads the file in the container, hashes it, and reconciles the record
     * against that — never the other way round.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    public function inspect(PreparedWorkspace $prepared): ?RuntimeConfiguration
    {
        try {
            $this->containers->confirmPreparedContainer($prepared);

            $runtime = $this->installation->inspect($prepared);

            if ($runtime === null) {
                throw OpenCodeException::runtimeNotInstalled($prepared->workspaceId());
            }

            $present = $this->examine($prepared, $this->systemPath());
            $record = $this->readRecord($prepared);

            if ($present['state'] === 'absent') {
                if ($record !== null && $record['container_id'] === $prepared->containerId) {
                    throw OpenCodeException::configurationMissing($this->systemPath());
                }

                return null;
            }

            return $this->reconcile($prepared, $runtime, $present, $record, null);
        } catch (OpenCodeException $e) {
            throw $e
                ->during('verification')
                ->inWorkspace($prepared->workspaceId(), $prepared->containerId);
        }
    }

    /**
     * The configuration this environment already has, when it is the approved
     * one, or null when the approved configuration still has to be installed.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function established(
        PreparedWorkspace $prepared,
        InstalledRuntime $runtime,
        NativeConfiguration $configuration,
    ): ?RuntimeConfiguration {
        $path = $this->systemPath();
        $present = $this->examine($prepared, $path);
        $record = $this->readRecord($prepared);

        if ($present['state'] === 'absent') {
            // A record of a configuration in *this* container with no file
            // there is an inconsistency, not a fresh start.
            if ($record !== null && $record['container_id'] === $prepared->containerId) {
                throw OpenCodeException::configurationMissing($path);
            }

            return null;
        }

        $established = $this->reconcile($prepared, $runtime, $present, $record, $configuration);

        // A deliberate administrator change to the approved baseline: Factory
        // ownership is established, so its own configuration may be replaced.
        return $established->configurationDigest === $configuration->installedDigest()
            ? $established
            : null;
    }

    /**
     * Reconcile what is in the container against what this workspace recorded.
     *
     * @param  array{state: string, sha256: string, owner: string, mode: string}  $present
     * @param  array<string, mixed>|null  $record
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function reconcile(
        PreparedWorkspace $prepared,
        InstalledRuntime $runtime,
        array $present,
        ?array $record,
        ?NativeConfiguration $configuration,
    ): RuntimeConfiguration {
        $path = $this->systemPath();

        if ($present['state'] !== 'present') {
            throw OpenCodeException::unsafeConfigurationPath($path, match ($present['state']) {
                'symlink' => 'it is a symbolic link',
                'irregular' => 'it is not a regular file',
                default => 'it could not be examined',
            });
        }

        if ($record === null || $record['container_id'] !== $prepared->containerId) {
            throw OpenCodeException::unmanagedConfiguration($path);
        }

        if (! hash_equals((string) $record['configuration_sha256'], $present['sha256'])) {
            throw OpenCodeException::configurationModified($path);
        }

        $state = $this->examineState($prepared);

        return (new RuntimeConfiguration(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            version: $runtime->version,
            executableSha256: $runtime->executableSha256,
            systemPath: $path,
            configurationDigest: $present['sha256'],
            fingerprint: (string) $record['fingerprint'],
            state: $this->stateDirectories(),
            providers: array_map(strval(...), (array) $record['providers']),
            agents: array_map(strval(...), (array) $record['agents']),
            defaultModel: (string) $record['default_model'],
            smallModel: (string) $record['small_model'],
            installedAt: (string) $record['configured_at'],
        ))->asReused([
            sprintf('the recorded configuration is this container\'s [%s]', $prepared->shortContainerId()),
            sprintf('the installed configuration matches the recorded digest %s', substr($present['sha256'], 0, 12)),
            sprintf('it is owned by %s, mode %s', $present['owner'], $present['mode']),
            $configuration !== null && $configuration->installedDigest() === $present['sha256']
                ? 'it is the configuration the approved baseline produces'
                : 'the approved baseline was not compared; this reports what is installed',
            ...$state['verified'],
            sprintf('OpenCode %s is installed, executable digest %s', $runtime->version, substr($runtime->executableSha256, 0, 12)),
        ]);
    }

    /**
     * Stage, install, verify and record one approved configuration.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function place(
        PreparedWorkspace $prepared,
        InstalledRuntime $runtime,
        NativeConfiguration $configuration,
    ): RuntimeConfiguration {
        $path = $this->systemPath();
        $staged = dirname($path).'/.'.basename($path).'.incoming';
        $source = $this->stage($prepared, $configuration);

        try {
            $this->prepareConfigurationDirectory($prepared, $path);

            $this->containers->copyInto($prepared, $source, $staged, $this->timeout());

            $install = $this->asRoot($prepared, ['sh', '-c', <<<'SH'
                staged=$1; final=$2
                if [ -L "$staged" ] || [ ! -f "$staged" ]; then echo 'fail=staged'; exit 1; fi
                if [ -L "$final" ]; then echo 'fail=symlink'; exit 1; fi
                chown root:root "$staged" || { echo 'fail=chown'; exit 1; }
                chmod 0644 "$staged" || { echo 'fail=chmod'; exit 1; }
                mv -f "$staged" "$final" || { echo 'fail=move'; exit 1; }
                echo installed
                SH, 'sh', $staged, $path]);

            if ($install->failed()) {
                $this->asRoot($prepared, ['rm', '-f', $staged]);

                throw OpenCodeException::configurationInstallationFailed(match (trim($install->output)) {
                    'fail=staged' => 'the transferred file was not where the transfer put it',
                    'fail=symlink' => 'the destination is a symbolic link',
                    'fail=chown' => 'it could not be given to root',
                    'fail=chmod' => 'its permissions could not be set',
                    'fail=move' => 'it could not be moved into the approved location',
                    default => 'the privileged installation step did not complete',
                });
            }
        } finally {
            @unlink($source);
        }

        $present = $this->examine($prepared, $path);

        if ($present['state'] !== 'present') {
            throw OpenCodeException::configurationInstallationFailed(
                'no regular file is at the approved location afterwards'
            );
        }

        if (! hash_equals($configuration->installedDigest(), $present['sha256'])) {
            throw OpenCodeException::configurationDigestMismatch($configuration->installedDigest(), $present['sha256']);
        }

        $state = $this->prepareState($prepared);

        $installed = new RuntimeConfiguration(
            workspaceId: $prepared->workspaceId(),
            containerId: $prepared->containerId,
            version: $runtime->version,
            executableSha256: $runtime->executableSha256,
            systemPath: $path,
            configurationDigest: $present['sha256'],
            fingerprint: $configuration->fingerprint($this->fingerprintMaterial()),
            state: $this->stateDirectories(),
            providers: $configuration->providerIds(),
            agents: $this->agentModes($configuration),
            defaultModel: $configuration->defaultModel(),
            smallModel: $configuration->smallModel(),
            installedAt: now()->toIso8601String(),
            verified: [
                sprintf('the approved configuration %s was transferred', substr($configuration->installedDigest(), 0, 12)),
                sprintf('it is installed at %s, owned by %s, mode %s', $path, $present['owner'], $present['mode']),
                'its digest inside the container matches what was transferred',
                'it contains no credential value: every provider key is an "{env:NAME}" reference',
                ...$state,
                sprintf('OpenCode %s is installed, executable digest %s', $runtime->version, substr($runtime->executableSha256, 0, 12)),
            ],
        );

        $this->writeRecord($prepared, $installed, $configuration);

        return $installed;
    }

    /**
     * Write the canonical configuration to a host file to transfer.
     *
     * Inside the workspace's own Factory metadata directory, mode 0600, and
     * removed again afterwards — never in a world-readable temporary
     * directory, and never inside the repository checkout.
     *
     * @throws OpenCodeException
     */
    private function stage(PreparedWorkspace $prepared, NativeConfiguration $configuration): string
    {
        $directory = dirname($this->recordPath($prepared));

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::configurationRecordNotWritable(sprintf('[%s] could not be created', $directory));
        }

        $path = $directory.DIRECTORY_SEPARATOR.'.opencode.json.outgoing';

        if (@file_put_contents($path, $configuration->canonical()) === false) {
            throw OpenCodeException::configurationRecordNotWritable(sprintf('[%s] could not be written', $path));
        }

        @chmod($path, 0o600);

        return $path;
    }

    /**
     * Make the Factory's configuration directory under /etc, refusing to
     * follow anything.
     *
     * Narrow by construction: /etc is examined and never modified, and only
     * /etc/opencode is created. A path component replaced with a symbolic link
     * stops the installation rather than being followed.
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function prepareConfigurationDirectory(PreparedWorkspace $prepared, string $path): void
    {
        $directory = dirname($path);

        $result = $this->asRoot($prepared, ['sh', '-c', <<<'SH'
            parent=$1; dir=$2
            if [ -L "$parent" ] || [ ! -d "$parent" ]; then echo 'unsafe=parent'; exit 1; fi
            if [ -L "$dir" ]; then echo 'unsafe=symlink'; exit 1; fi
            if [ -e "$dir" ] && [ ! -d "$dir" ]; then echo 'unsafe=notdirectory'; exit 1; fi
            mkdir -p "$dir" || { echo 'unsafe=create'; exit 1; }
            chown root:root "$dir" || { echo 'unsafe=own'; exit 1; }
            chmod 0755 "$dir" || { echo 'unsafe=mode'; exit 1; }
            echo ready
            SH, 'sh', dirname($directory), $directory]);

        if ($result->failed()) {
            throw match (trim($result->output)) {
                'unsafe=parent' => OpenCodeException::unsafeConfigurationPath($path, 'its parent directory is a symbolic link or not a directory'),
                'unsafe=symlink' => OpenCodeException::unsafeConfigurationPath($path, 'its directory is a symbolic link'),
                'unsafe=notdirectory' => OpenCodeException::unsafeConfigurationPath($path, 'its directory is not a directory'),
                default => OpenCodeException::configurationInstallationFailed('the configuration directory could not be prepared'),
            };
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Native runtime state
    |--------------------------------------------------------------------------
    |
    | One state root per container, outside the repository checkout and outside
    | the development user's ordinary home, with HOME and the XDG directories
    | pointed into it. Workspaces are isolated by having separate containers
    | and therefore separate state — never by native project identity, which
    | the study found to be identical across workspaces because every Factory
    | checkout is mounted at the same path.
    |
    */

    /**
     * Create the native state directories, without disturbing what is in them.
     *
     * Idempotent and additive: a directory that exists is left alone, its
     * contents are never read, removed or replaced, and ownership is set on
     * the directories themselves rather than recursively, so existing session
     * data survives repeated configuration untouched.
     *
     * @return array<int, string>
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function prepareState(PreparedWorkspace $prepared): array
    {
        $root = $this->statePath();

        $result = $this->asRoot($prepared, ['sh', '-c', <<<'SH'
            root=$1; user=$2; shift 2
            parent=$(dirname "$root")
            if [ -L "$parent" ] || [ -L "$root" ]; then echo 'unsafe=symlink'; exit 1; fi
            mkdir -p "$parent" || { echo 'unsafe=create'; exit 1; }
            chown root:root "$parent" && chmod 0755 "$parent" || { echo 'unsafe=own'; exit 1; }
            for name in "$@"; do
                d="$root/$name"
                if [ -L "$d" ]; then echo 'unsafe=symlink'; exit 1; fi
                if [ -e "$d" ] && [ ! -d "$d" ]; then echo 'unsafe=notdirectory'; exit 1; fi
            done
            mkdir -p "$root" || { echo 'unsafe=create'; exit 1; }
            chown "$user" "$root" || { echo 'unsafe=own'; exit 1; }
            chmod 0700 "$root" || { echo 'unsafe=mode'; exit 1; }
            for name in "$@"; do
                d="$root/$name"
                mkdir -p "$d" || { echo 'unsafe=create'; exit 1; }
                chown "$user" "$d" || { echo 'unsafe=own'; exit 1; }
                chmod 0700 "$d" || { echo 'unsafe=mode'; exit 1; }
            done
            echo ready
            SH, 'sh', $root, $prepared->remoteUser, ...self::STATE_DIRECTORIES]);

        if ($result->failed()) {
            throw OpenCodeException::stateDirectoryFailed(match (trim($result->output)) {
                'unsafe=symlink' => 'one of them is a symbolic link',
                'unsafe=notdirectory' => 'one of them exists and is not a directory',
                'unsafe=own', 'unsafe=mode' => 'they could not be given to the development user',
                default => 'they could not be created',
            });
        }

        $state = $this->examineState($prepared);

        if ($state['missing'] !== []) {
            throw OpenCodeException::stateDirectoryFailed(sprintf(
                '[%s] is not present and writable by the development user afterwards',
                implode(', ', $state['missing']),
            ));
        }

        return $state['verified'];
    }

    /**
     * What the native state directories are, as the development user sees
     * them.
     *
     * @return array{verified: array<int, string>, missing: array<int, string>}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function examineState(PreparedWorkspace $prepared): array
    {
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
            root=$1; shift
            for name in "$@"; do
                d="$root/$name"
                if [ -d "$d" ] && [ -w "$d" ]; then printf 'state_%s=writable\n' "$name"
                elif [ -d "$d" ]; then printf 'state_%s=readonly\n' "$name"
                else printf 'state_%s=absent\n' "$name"; fi
            done
            SH, 'sh', $this->statePath(), ...self::STATE_DIRECTORIES]);

        $facts = $result->failed() ? [] : $this->parse($result->output);
        $missing = [];

        foreach (self::STATE_DIRECTORIES as $name) {
            if (($facts['state_'.$name] ?? '') !== 'writable') {
                $missing[] = $this->statePath().'/'.$name;
            }
        }

        return [
            'missing' => $missing,
            'verified' => $missing === [] ? [
                sprintf('the native state directories under %s exist and are writable by [%s]',
                    $this->statePath(), $prepared->remoteUser),
                'they are outside the repository checkout, and no existing session data was altered',
            ] : [],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Looking at the container
    |--------------------------------------------------------------------------
    */

    /**
     * What is at one path inside the container, as the development user sees
     * it.
     *
     * @return array{state: string, sha256: string, owner: string, mode: string}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function examine(PreparedWorkspace $prepared, string $path): array
    {
        $result = $this->asDevelopmentUser($prepared, ['sh', '-c', <<<'SH'
            path=$1
            if [ -L "$path" ]; then echo 'config=symlink'; exit 0; fi
            if [ ! -e "$path" ]; then echo 'config=absent'; exit 0; fi
            if [ ! -f "$path" ]; then echo 'config=irregular'; exit 0; fi
            echo 'config=present'
            printf 'sha256=%s\n' "$(sha256sum "$path" | cut -d' ' -f1)"
            printf 'owner=%s\n' "$(stat -c '%U:%G' "$path" 2>/dev/null || echo unknown)"
            printf 'mode=%s\n' "$(stat -c '%a' "$path" 2>/dev/null || echo unknown)"
            SH, 'sh', $path]);

        if ($result->failed()) {
            throw OpenCodeException::configurationInstallationFailed('the configuration location could not be examined');
        }

        $facts = $this->parse($result->output);
        $state = (string) ($facts['config'] ?? 'unknown');
        $digest = strtolower((string) ($facts['sha256'] ?? ''));

        if ($state === 'present' && preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
            throw OpenCodeException::configurationInstallationFailed(
                'the installed configuration could not be hashed inside the container'
            );
        }

        return [
            'state' => $state,
            'sha256' => $digest,
            'owner' => preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', (string) ($facts['owner'] ?? '')) === 1 ? (string) $facts['owner'] : 'unknown',
            'mode' => preg_match('/^[0-7]{3,4}$/', (string) ($facts['mode'] ?? '')) === 1 ? (string) $facts['mode'] : 'unknown',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | The workspace's own configuration record
    |--------------------------------------------------------------------------
    |
    | One small JSON file beside the checkout — never inside it — recording
    | which configuration this workspace has, plus a credential-free snapshot
    | of exactly what was installed. It is not an entity, not a table and not a
    | history: future instrumentation has to be able to say which providers,
    | models, permissions and prices an invocation ran under, and this is what
    | lets it.
    |
    */

    /** Where one workspace's configuration record lives. */
    public function recordPath(PreparedWorkspace $prepared): string
    {
        return $prepared->workspace->path.DIRECTORY_SEPARATOR.self::DIRECTORY.DIRECTORY_SEPARATOR.self::RECORD;
    }

    /** Where the credential-free snapshot of the installed configuration lives. */
    public function snapshotPath(PreparedWorkspace $prepared): string
    {
        return $prepared->workspace->path.DIRECTORY_SEPARATOR.self::DIRECTORY.DIRECTORY_SEPARATOR.self::SNAPSHOT;
    }

    /**
     * The recorded configuration, or null when there is none to read.
     *
     * @return array<string, mixed>|null
     *
     * @throws OpenCodeException
     */
    private function readRecord(PreparedWorkspace $prepared): ?array
    {
        $path = $this->recordPath($prepared);

        if (! is_file($path)) {
            return null;
        }

        $record = json_decode((string) @file_get_contents($path), true);

        if (! is_array($record)) {
            throw OpenCodeException::configurationRecordNotReadable('it is not readable as JSON');
        }

        if ((string) ($record['workspace_id'] ?? '') !== $prepared->workspaceId()) {
            throw OpenCodeException::configurationRecordNotReadable('it names a different workspace');
        }

        foreach (['container_id', 'configuration_sha256', 'fingerprint'] as $key) {
            if (preg_match('/^[0-9a-f]{64}$/', (string) ($record[$key] ?? '')) !== 1) {
                throw OpenCodeException::configurationRecordNotReadable('it does not describe a complete configuration');
            }
        }

        return $record;
    }

    /** @throws OpenCodeException */
    private function writeRecord(
        PreparedWorkspace $prepared,
        RuntimeConfiguration $configured,
        NativeConfiguration $configuration,
    ): void {
        $this->write($this->recordPath($prepared), (string) json_encode(
            $configured->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        // The snapshot is exactly the bytes in the container, which validation
        // has established hold no credential value.
        $this->write($this->snapshotPath($prepared), $configuration->canonical());
    }

    /** @throws OpenCodeException */
    private function write(string $path, string $contents): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::configurationRecordNotWritable(sprintf('[%s] could not be created', $directory));
        }

        $staged = $path.'.incoming';

        if (@file_put_contents($staged, $contents) === false || ! @rename($staged, $path)) {
            @unlink($staged);

            throw OpenCodeException::configurationRecordNotWritable(sprintf('[%s] could not be written', $path));
        }

        @chmod($path, 0o600);
    }

    /*
    |--------------------------------------------------------------------------
    | Paths and settings
    |--------------------------------------------------------------------------
    */

    /** The administrator-owned configuration document, on the Factory host. */
    public function configurationPath(): string
    {
        return (string) config('factory.opencode.configuration.path');
    }

    /** Where the configuration is installed inside a prepared container. */
    public function systemPath(): string
    {
        return (string) config('factory.opencode.configuration.system_path');
    }

    /** The native state root inside a prepared container. */
    public function statePath(): string
    {
        return rtrim((string) config('factory.opencode.configuration.state_path'), '/');
    }

    /**
     * The native state directories, as name => absolute container path.
     *
     * @return array<string, string>
     */
    public function stateDirectories(): array
    {
        $directories = [];

        foreach (self::STATE_DIRECTORIES as $name) {
            $directories[$name] = $this->statePath().'/'.$name;
        }

        return $directories;
    }

    /**
     * The non-secret runtime settings an invocation runs with.
     *
     * @return array<string, string>
     */
    public function runtimeSettings(): array
    {
        $state = $this->stateDirectories();

        return array_merge([
            'HOME' => $state['home'],
            'XDG_CONFIG_HOME' => $state['config'],
            'XDG_DATA_HOME' => $state['data'],
            'XDG_CACHE_HOME' => $state['cache'],
            'XDG_STATE_HOME' => $state['state'],
        ], self::SETTINGS);
    }

    /**
     * Who the agent's commits are by.
     *
     * The isolated HOME has no Git configuration in it, and without an identity
     * Git refuses to commit at all. It is not authentication.
     *
     * @return array<string, string>
     */
    private function commitIdentity(): array
    {
        $name = (string) config('factory.git.author.name');
        $email = (string) config('factory.git.author.email');

        return [
            'GIT_AUTHOR_NAME' => $name,
            'GIT_AUTHOR_EMAIL' => $email,
            'GIT_COMMITTER_NAME' => $name,
            'GIT_COMMITTER_EMAIL' => $email,
        ];
    }

    /**
     * The runtime isolation material the fingerprint covers.
     *
     * Non-secret and workspace-independent: the same approved configuration
     * fingerprints identically in every workspace, which is what makes the
     * fingerprint a statement about the configuration rather than about a
     * container.
     *
     * @return array<string, mixed>
     */
    public function fingerprintMaterial(): array
    {
        return [
            'system_path' => $this->systemPath(),
            'settings' => $this->runtimeSettings(),
            'cleared' => self::CLEARED,
        ];
    }

    /** The approved configuration's fingerprint, without touching a container. */
    public function fingerprintOf(NativeConfiguration $configuration): string
    {
        return $configuration->fingerprint($this->fingerprintMaterial());
    }

    /**
     * Agent identifiers and their modes, for the record and for inspection.
     *
     * @return array<string, string>
     */
    private function agentModes(NativeConfiguration $configuration): array
    {
        $modes = [];

        foreach ($configuration->agentIds() as $id) {
            $modes[$id] = in_array($id, $configuration->agentIdsInMode('primary'), true) ? 'primary' : 'subagent';
        }

        return $modes;
    }

    /*
    |--------------------------------------------------------------------------
    | Plumbing
    |--------------------------------------------------------------------------
    */

    /** @throws WorkspaceException */
    private function asRoot(PreparedWorkspace $prepared, array $command): CommandResult
    {
        return $this->containers->executeAsRoot($prepared, $command, $this->timeout());
    }

    /** @throws WorkspaceException */
    private function asDevelopmentUser(PreparedWorkspace $prepared, array $command): CommandResult
    {
        return $this->containers->executeAsDevelopmentUser(
            $prepared,
            $command,
            ['OPENCODE_DISABLE_AUTOUPDATE' => '1'],
            $this->timeout(),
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

    private function timeout(): int
    {
        return (int) config('factory.opencode.install_timeout');
    }
}
