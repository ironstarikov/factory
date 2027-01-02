<?php

namespace App\Workspaces;

use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The Factory's one way of turning a source checkout into a working
 * development environment.
 *
 * It provisions an environment for an existing Workspace, executes commands
 * inside it, and releases its container resources. It is extracted from the
 * Workspace Manager because the two answer different questions — "can I get
 * the source?" and "can I work on it?" — and because Git and the Dev Container
 * CLI have nothing in common beyond both being subprocesses.
 *
 * The one architectural rule behind all of it: **the repository owns its
 * development environment.** The Factory does not detect programming
 * languages, read dependency manifests, install anything, or know what any
 * particular project needs. It runs the repository's own
 * ".devcontainer/devcontainer.json" through the standard Dev Container CLI and
 * waits for the lifecycle hooks the repository declared. There is no
 * Factory-specific environment manifest and no language-specific branch
 * anywhere in this file.
 *
 * It is deliberately concrete. Docker is the only container runtime, the
 * Dev Container CLI is the only provisioning tool, and there is no provider
 * interface for either.
 *
 * Three rules shape the implementation:
 *
 * - **No Factory secret reaches a dev container.** Every subprocess here runs
 *   with a deliberately minimal environment: the inherited host environment is
 *   reduced to the handful of variables Docker and Node need, and everything
 *   else — repository PATs, AI provider keys, the application key, intake
 *   credentials, database credentials, the host SSH agent — is actively
 *   removed. That also closes the "${localEnv:…}" path, by which a repository
 *   definition could otherwise ask for a host variable by name.
 * - **Success is proven, never assumed.** A container existing is not success:
 *   the CLI's machine-readable outcome is validated, the container identity it
 *   reports is confirmed with Docker, and the environment then has to pass
 *   readiness checks before a PreparedWorkspace exists at all.
 * - **No subprocess output is forwarded.** Failures are classified by how a
 *   command failed; the sentence an operator reads is written in
 *   WorkspaceException. Raw output is retained on disk, inside the failed
 *   workspace, for an operator to go and read — never in a log or an API
 *   response.
 */
class DevContainers
{
    /**
     * The label that says which workspace an environment belongs to.
     *
     * This is the Factory's proof of ownership. It is passed as an
     * "--id-label" to every CLI invocation, so the CLI sets it on the
     * container it creates and uses it to find that container again, and a
     * release will not remove a resource that does not carry it.
     */
    public const WORKSPACE_LABEL = 'factory.workspace';

    /**
     * The label the Dev Container CLI would otherwise infer from the workspace
     * folder.
     *
     * Passing "--id-label" replaces the labels the CLI infers, so this one is
     * supplied explicitly to keep an environment discoverable by the
     * convention the rest of the Dev Container ecosystem uses. It is a second,
     * independent statement of the same identity: the repository path contains
     * the workspace ULID, so it is unique to one workspace by construction.
     */
    public const FOLDER_LABEL = 'devcontainer.local_folder';

    /** Docker Compose's own label for the project a container belongs to. */
    private const COMPOSE_PROJECT_LABEL = 'com.docker.compose.project';

    /**
     * Host environment variables the tools below are allowed to inherit.
     *
     * Everything the Docker CLI needs to find and authenticate to a daemon,
     * everything Node needs to run, and nothing else. This is an allow list
     * rather than a deny list on purpose: a deny list is a promise to have
     * thought of every secret an operator might ever export.
     */
    private const INHERITED = [
        'PATH',
        'HOME',
        'USER',
        'LOGNAME',
        'TMPDIR',
        'LANG',
        'LC_ALL',
        'LC_CTYPE',
        'XDG_RUNTIME_DIR',
        'DOCKER_HOST',
        'DOCKER_CONTEXT',
        'DOCKER_CONFIG',
        'DOCKER_CERT_PATH',
        'DOCKER_TLS_VERIFY',
    ];

    /**
     * Variables removed whether this process has them or not.
     *
     * The allow list above already removes these; they are named a second time
     * so that the guarantee is visible in the code, and assertable in a test,
     * rather than being an emergent property of a list of what is kept.
     */
    private const NEVER = [
        'GH_TOKEN',
        'GITHUB_TOKEN',
        'GH_CONFIG_DIR',
        'APP_KEY',
        'FACTORY_INTAKE_TOKEN',
        'FACTORY_QUALIFICATION_API_KEY',
        'OPENAI_API_KEY',
        'ANTHROPIC_API_KEY',
        'AI_OPENAI_API_KEY',
        'DB_PASSWORD',
        'DB_USERNAME',
        'DB_HOST',
        'DATABASE_URL',
        'REDIS_PASSWORD',
        'MAIL_PASSWORD',
        'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY',
        'AWS_SESSION_TOKEN',
        'SSH_AUTH_SOCK',
        'SSH_AGENT_PID',
        'GIT_ASKPASS',
        'SSH_ASKPASS',
        'GPG_AGENT_INFO',
    ];

    /**
     * Variables a command inside a container needs in order to be a command.
     *
     * Overriding one of these with an empty value would break the invocation
     * rather than isolate it, so neutralising them is refused. Overriding
     * HOME deliberately, with a value, is a different thing and is allowed —
     * that is how the engineering runtime gets a state directory of its own.
     */
    private const ESSENTIAL = ['PATH', 'HOME', 'USER', 'LOGNAME', 'SHELL', 'TERM', 'LANG', 'PWD'];

    /** Where the last retained diagnostics were written, for the failure report. */
    private ?string $diagnosticsPath = null;

    /*
    |--------------------------------------------------------------------------
    | Provisioning
    |--------------------------------------------------------------------------
    */

    /**
     * Provision the development environment an existing checkout declares.
     *
     * The repository's definition is located and checked first, then read
     * through the CLI's own interpreter, then evaluated against the
     * Development Environment Contract, and only then is anything built. What
     * comes back is validated against Docker before any readiness check runs,
     * and the readiness checks have to pass before a PreparedWorkspace exists.
     *
     * The checkout is not touched: the working branch stays checked out, HEAD
     * stays where it was, and nothing is cleaned, reset or re-cloned.
     *
     * @throws WorkspaceException
     */
    public function provision(Workspace $workspace): PreparedWorkspace
    {
        $containerId = null;

        try {
            $configPath = $this->definitionPath($workspace);

            $configuration = $this->readConfiguration($workspace, $configPath);
            $this->refuseUnsupportedConfiguration($configuration);

            $outcome = $this->up($workspace, $configPath);
            $containerId = $outcome['containerId'];

            $container = $this->inspectContainer($workspace->id, $containerId);
            $this->confirmContainer($workspace, $container);

            // Readiness is marked as its own stage: an environment that would
            // not build and one that built and then came up unusable are
            // different findings, and a caller that reports stages should not
            // have to tell them apart by reading a sentence.
            try {
                $readiness = $this->verifyReadiness(
                    $workspace,
                    $configPath,
                    $outcome['remoteWorkspaceFolder'],
                );
            } catch (WorkspaceException $e) {
                throw $e->during('readiness');
            }

            return new PreparedWorkspace(
                workspace: $workspace,
                containerId: $containerId,
                containerWorkspaceFolder: $outcome['remoteWorkspaceFolder'],
                remoteUser: $outcome['remoteUser'],
                configPath: $configPath,
                idLabels: $this->idLabels($workspace),
                composeProject: self::composeProject($workspace->id),
                readiness: $readiness,
            );
        } catch (WorkspaceException $e) {
            // Nothing is rebuilt, replaced or removed. The workspace and
            // whatever the environment left behind are preserved exactly as
            // they are, and where to go and look is the whole of the recovery
            // story.
            throw $e
                ->during('environment')
                ->inWorkspace($workspace->id, $workspace->path, $workspace->repositoryPath)
                ->withContainer($containerId)
                ->withDiagnostics($this->diagnosticsPath);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The development environment contract
    |--------------------------------------------------------------------------
    |
    | Two questions, asked in this order: is there a definition, and is it one
    | the Factory is willing to provision? Neither is answered by executing
    | anything the repository controls.
    |
    */

    /**
     * Locate the repository's Dev Container definition, and prove it belongs
     * to this checkout.
     *
     * Exactly one path is accepted. The alternatives the specification allows
     * — a root ".devcontainer.json", or any number of
     * ".devcontainer/<name>/devcontainer.json" variants — are deliberately not
     * searched for, because the Factory then has to choose between them, and
     * the resolved path is passed to the CLI explicitly so that it cannot
     * choose differently either.
     *
     * The resolved real path must sit inside the checkout. A ".devcontainer"
     * that is a symbolic link to somewhere else on the host is a definition
     * the Factory did not acquire, and it is refused rather than followed.
     *
     * @throws WorkspaceException
     */
    private function definitionPath(Workspace $workspace): string
    {
        $relative = '.devcontainer'.DIRECTORY_SEPARATOR.'devcontainer.json';
        $path = $workspace->repositoryPath.DIRECTORY_SEPARATOR.$relative;

        if (! is_file($path)) {
            throw WorkspaceException::missingDevContainerDefinition($relative);
        }

        if (! is_readable($path)) {
            throw WorkspaceException::unreadableDevContainerDefinition($relative);
        }

        $resolved = realpath($path);
        $checkout = realpath($workspace->repositoryPath);

        if ($resolved === false || $checkout === false
            || ! str_starts_with($resolved, rtrim($checkout, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw WorkspaceException::definitionOutsideWorkspace($relative);
        }

        return $resolved;
    }

    /**
     * Read the repository's definition through the CLI's own interpreter.
     *
     * The Factory does not parse devcontainer.json. The format is JSON with
     * comments and trailing commas, it inherits configuration from features
     * and from image metadata, and a Compose-based definition is spread across
     * files the CLI resolves; a parser written here would be a second, worse
     * implementation of all of that. "read-configuration" is the standard
     * answer, it is read-only, and it executes nothing the repository
     * controls.
     *
     * @return array{configuration: array<string, mixed>, mergedConfiguration: array<string, mixed>, workspace: array<string, mixed>}
     *
     * @throws WorkspaceException
     */
    private function readConfiguration(Workspace $workspace, string $configPath): array
    {
        $result = $this->run(
            [
                'devcontainer', 'read-configuration',
                '--workspace-folder', $workspace->repositoryPath,
                '--config', $configPath,
                '--include-merged-configuration',
            ],
            $workspace->id,
            $this->provisionTimeout(),
            'Reading the Dev Container definition',
            'FACTORY_DEVCONTAINER_PROVISION_TIMEOUT',
            $workspace,
        );

        if (! $result->successful()) {
            $this->refuseUnreachableDocker($result);
            $this->requireAnsweringDocker($workspace->id);

            throw WorkspaceException::invalidConfiguration(
                'the Dev Container CLI could not interpret it'
            );
        }

        $configuration = json_decode(trim($this->lastLine($result->output())), true);

        if (! is_array($configuration) || ! is_array($configuration['configuration'] ?? null)) {
            throw WorkspaceException::invalidConfiguration(
                'the Dev Container CLI did not return a readable configuration'
            );
        }

        return [
            'configuration' => $configuration['configuration'],
            'mergedConfiguration' => is_array($configuration['mergedConfiguration'] ?? null)
                ? $configuration['mergedConfiguration']
                : [],
            'workspace' => is_array($configuration['workspace'] ?? null) ? $configuration['workspace'] : [],
        ];
    }

    /**
     * Refuse a definition that asks for something outside the contract.
     *
     * This is not a sandbox, and this file does not pretend otherwise. The
     * Factory runs only explicitly registered, trusted repositories, and a
     * repository's lifecycle hooks run arbitrary code inside the container by
     * design — that is what a development environment is. What these checks do
     * is refuse the specific requests that would move that code *out* of the
     * container or hand it the host: an "initializeCommand", which runs on the
     * host before anything is built; a privileged container or added
     * capabilities; the Docker socket; a bind mount of an unrelated host
     * directory; and a published host port, which would make two workspaces
     * collide.
     *
     * Both the repository's own configuration and the configuration merged
     * from its features are evaluated, because a feature can contribute
     * "privileged", "capAdd" and mounts of its own. Configuration inherited
     * from an image's metadata label, and anything a Compose file asks for,
     * cannot be seen here at all — those are caught after provisioning, by
     * inspecting what Docker actually created.
     *
     * @param  array{configuration: array<string, mixed>, mergedConfiguration: array<string, mixed>, workspace: array<string, mixed>}  $configuration
     *
     * @throws WorkspaceException
     */
    private function refuseUnsupportedConfiguration(array $configuration): void
    {
        $definitions = [$configuration['configuration'], $configuration['mergedConfiguration']];

        foreach ($definitions as $definition) {
            foreach (['initializeCommand', 'initializeCommands'] as $key) {
                if (($definition[$key] ?? null) !== null && $definition[$key] !== []) {
                    throw WorkspaceException::unsupportedConfiguration(
                        'it declares an "initializeCommand", which runs on the Factory host rather than in the container'
                    );
                }
            }

            if (($definition['privileged'] ?? false) === true) {
                throw WorkspaceException::unsupportedConfiguration('it requests a privileged container');
            }

            if (($definition['capAdd'] ?? []) !== []) {
                throw WorkspaceException::unsupportedConfiguration('it requests additional Linux capabilities');
            }

            foreach ((array) ($definition['securityOpt'] ?? []) as $option) {
                if (str_contains((string) $option, 'unconfined')) {
                    throw WorkspaceException::unsupportedConfiguration(
                        'it requests an unconfined security profile'
                    );
                }
            }

            if (($definition['appPort'] ?? []) !== [] && ($definition['appPort'] ?? null) !== null) {
                throw WorkspaceException::unsupportedConfiguration(
                    'it publishes a fixed host port with "appPort", which independent workspaces would fight over. '
                        .'Use "forwardPorts", which publishes nothing'
                );
            }

            $this->refuseUnsupportedRunArguments((array) ($definition['runArgs'] ?? []));
            $this->refuseUnsupportedMounts(
                (array) ($definition['mounts'] ?? []),
                $this->parseMount($configuration['workspace']['workspaceMount'] ?? '')['source'] ?? '',
            );
        }
    }

    /**
     * Refuse raw Docker arguments that would undo the checks above.
     *
     * "runArgs" is passed straight to "docker run", so every restriction
     * expressed in devcontainer.json's own vocabulary can also be asked for
     * here. Ordinary entries — "--init", "--shm-size" and the like — are left
     * alone.
     *
     * @param  array<int, mixed>  $arguments
     *
     * @throws WorkspaceException
     */
    private function refuseUnsupportedRunArguments(array $arguments): void
    {
        $refused = [
            '--privileged' => 'a privileged container',
            '--cap-add' => 'additional Linux capabilities',
            '--security-opt' => 'a modified security profile',
            '--device' => 'a host device',
            '--pid' => 'a shared host process namespace',
            '--ipc' => 'a shared host IPC namespace',
            '--userns' => 'a modified user namespace',
            '--volume' => 'a mount the Factory cannot evaluate',
            '--mount' => 'a mount the Factory cannot evaluate',
            '--publish' => 'a fixed host port',
            '-p' => 'a fixed host port',
            '-v' => 'a mount the Factory cannot evaluate',
        ];

        foreach ($arguments as $argument) {
            $name = explode('=', (string) $argument, 2)[0];

            if (isset($refused[$name])) {
                throw WorkspaceException::unsupportedConfiguration(
                    sprintf('its "runArgs" request %s', $refused[$name])
                );
            }

            if ($name === '--network' && str_contains((string) $argument, 'host')) {
                throw WorkspaceException::unsupportedConfiguration('its "runArgs" request the host network');
            }
        }
    }

    /**
     * Refuse mounts that reach outside the acquired checkout.
     *
     * Volume mounts are the repository's business: a development environment
     * needs somewhere to put platform-specific dependencies, and that is a
     * container concern. Bind mounts are not, because a bind mount names a
     * path on the Factory host. The one bind mount that is expected is the
     * workspace itself, which the CLI contributes and which this does not see.
     *
     * @param  array<int, mixed>  $mounts
     *
     * @throws WorkspaceException
     */
    private function refuseUnsupportedMounts(array $mounts, string $checkout): void
    {
        foreach ($mounts as $mount) {
            $parsed = $this->parseMount($mount);
            $source = $parsed['source'] ?? '';

            if (($parsed['type'] ?? 'bind') !== 'bind') {
                continue;
            }

            if (preg_match('#(^|/)docker\.sock$#', $source) === 1) {
                throw WorkspaceException::unsupportedConfiguration(
                    'it mounts the host Docker socket, which hands the container control of the Factory host'
                );
            }

            $inside = $checkout !== '' && ($source === $checkout
                || str_starts_with($source, rtrim($checkout, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR));

            if ($source !== '' && ! $inside && str_starts_with($source, DIRECTORY_SEPARATOR)) {
                throw WorkspaceException::unsupportedConfiguration(
                    'it bind-mounts a host directory from outside the acquired checkout'
                );
            }
        }
    }

    /**
     * One devcontainer.json mount, as a map.
     *
     * Mounts are written either as an object or as a comma-separated string in
     * Docker's own "--mount" syntax; the CLI accepts both, so both are read.
     *
     * @return array<string, string>
     */
    private function parseMount(mixed $mount): array
    {
        if (is_array($mount)) {
            return array_change_key_case(array_map(fn ($value) => (string) $value, array_filter(
                $mount,
                fn ($value) => is_scalar($value),
            )));
        }

        $parsed = [];

        foreach (explode(',', (string) $mount) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parsed[strtolower(trim($key))] = trim($value);
        }

        return $parsed;
    }

    /*
    |--------------------------------------------------------------------------
    | Bringing the environment up
    |--------------------------------------------------------------------------
    */

    /**
     * Run "devcontainer up" and validate what it reports.
     *
     * The command is the specification's own: the repository's definition, the
     * repository's checkout as the workspace folder — not the workspace
     * directory above it — and no option that would weaken the result.
     *
     * The options that are *absent* are the load-bearing part. The CLI runs
     * the lifecycle chain — onCreateCommand, updateContentCommand,
     * postCreateCommand, postStartCommand, postAttachCommand — and awaits all
     * of it; it stops early only when asked to, with
     * "--skip-non-blocking-commands", which stops after whatever the
     * definition's "waitFor" names (updateContentCommand by default), or with
     * "--skip-post-create" or "--prebuild". None of those is ever passed here,
     * so a successful "up" means the repository's own mandatory preparation
     * has finished — not that a container exists. Nothing forces a rebuild and
     * nothing replaces an existing container either.
     *
     * @return array{containerId: string, remoteUser: string, remoteWorkspaceFolder: string}
     *
     * @throws WorkspaceException
     */
    private function up(Workspace $workspace, string $configPath): array
    {
        $command = ['devcontainer', 'up',
            '--workspace-folder', $workspace->repositoryPath,
            '--config', $configPath,
        ];

        foreach ($this->idLabels($workspace) as $name => $value) {
            $command[] = '--id-label';
            $command[] = $name.'='.$value;
        }

        $result = $this->run(
            $command,
            $workspace->id,
            $this->provisionTimeout(),
            'Provisioning the development environment',
            'FACTORY_DEVCONTAINER_PROVISION_TIMEOUT',
            $workspace,
        );

        $outcome = json_decode(trim($this->lastLine($result->output())), true);
        $outcome = is_array($outcome) ? $outcome : [];

        if (! $result->successful() || ($outcome['outcome'] ?? null) !== 'success') {
            $this->refuseUnreachableDocker($result);
            $this->requireAnsweringDocker($workspace->id);

            throw $this->explainProvisioningFailure($result, $outcome);
        }

        $containerId = (string) ($outcome['containerId'] ?? '');
        $containerWorkspaceFolder = (string) ($outcome['remoteWorkspaceFolder'] ?? '');

        // A reported success with an unusable body is an invalid response, not
        // a success: everything after this point is addressed to the container
        // named here.
        if (preg_match('/^[0-9a-f]{12,64}$/', $containerId) !== 1) {
            throw WorkspaceException::invalidProvisioningResponse('it names no usable container');
        }

        if (! str_starts_with($containerWorkspaceFolder, '/')) {
            throw WorkspaceException::invalidProvisioningResponse(
                'it names no absolute workspace folder inside the container'
            );
        }

        return [
            'containerId' => $containerId,
            // The CLI reports the development user; an empty value is not
            // substituted with a guess, because "root" is the wrong guess.
            'remoteUser' => (string) ($outcome['remoteUser'] ?? ''),
            'remoteWorkspaceFolder' => $containerWorkspaceFolder,
        ];
    }

    /**
     * Say which kind of provisioning failure this was.
     *
     * Classified from how the command failed, not quoted from what it said.
     * The CLI reports its own outcome in the machine-readable result, and the
     * distinctions that matter to an operator — a definition that will never
     * build, a build that failed, preparation that failed — are the ones that
     * decide what they do next.
     *
     * @param  array<string, mixed>  $outcome
     */
    private function explainProvisioningFailure(ProcessResult $result, array $outcome): WorkspaceException
    {
        $reported = implode("\n", [
            (string) ($outcome['message'] ?? ''),
            (string) ($outcome['description'] ?? ''),
            $result->errorOutput(),
        ]);

        return match (true) {
            preg_match('/onCreateCommand|updateContentCommand|postCreateCommand|postStartCommand|postAttachCommand/i', $reported) === 1 => WorkspaceException::environmentPreparationFailed(),
            preg_match('/docker build|failed to solve|Dockerfile|error building|returned a non-zero code/i', $reported) === 1 => WorkspaceException::buildFailed(),
            preg_match('/Dev container config|configuration file|not found in|Could not find a devcontainer/i', $reported) === 1 => WorkspaceException::invalidConfiguration('the Dev Container CLI could not resolve it'),
            default => WorkspaceException::provisioningFailed(),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Confirming what was created
    |--------------------------------------------------------------------------
    */

    /**
     * Confirm the container the CLI named is this workspace's, is running, and
     * is not something the contract refuses.
     *
     * This is where the gap left by static inspection closes. Configuration
     * inherited from an image's metadata label, and everything a Compose file
     * asks for, is invisible before provisioning; the container Docker
     * actually created is authoritative about all of it. An environment that
     * fails here is reported with its container identity and left running for
     * inspection: it has already been built, and silently removing the
     * evidence would be the wrong repair.
     *
     * @param  array<string, mixed>  $container
     *
     * @throws WorkspaceException
     */
    private function confirmContainer(Workspace $workspace, array $container): void
    {
        $labels = (array) data_get($container, 'Config.Labels', []);

        if (($labels[self::WORKSPACE_LABEL] ?? null) !== $workspace->id) {
            throw WorkspaceException::containerIdentityNotConfirmed(
                'it does not carry this workspace\'s identity label'
            );
        }

        if (($labels[self::FOLDER_LABEL] ?? null) !== $workspace->repositoryPath) {
            throw WorkspaceException::containerIdentityNotConfirmed(
                'it was not created from this workspace\'s checkout'
            );
        }

        if (data_get($container, 'State.Running') !== true) {
            throw WorkspaceException::containerNotRunning((string) data_get($container, 'Id', ''));
        }

        $this->refuseUnsupportedContainer($container, $workspace->repositoryPath);
    }

    /**
     * Refuse a container whose host configuration is outside the contract.
     *
     * @param  array<string, mixed>  $container
     *
     * @throws WorkspaceException
     */
    private function refuseUnsupportedContainer(array $container, string $checkout): void
    {
        if (data_get($container, 'HostConfig.Privileged') === true) {
            throw WorkspaceException::unsupportedEnvironment('it was created as a privileged container');
        }

        if ((array) data_get($container, 'HostConfig.CapAdd', []) !== []) {
            throw WorkspaceException::unsupportedEnvironment('it was granted additional Linux capabilities');
        }

        foreach ((array) data_get($container, 'HostConfig.SecurityOpt', []) as $option) {
            if (str_contains((string) $option, 'unconfined')) {
                throw WorkspaceException::unsupportedEnvironment('it runs with an unconfined security profile');
            }
        }

        if (str_starts_with((string) data_get($container, 'HostConfig.NetworkMode', ''), 'host')) {
            throw WorkspaceException::unsupportedEnvironment('it shares the Factory host network');
        }

        if ((array) data_get($container, 'HostConfig.PortBindings', []) !== []) {
            throw WorkspaceException::unsupportedEnvironment(
                'it publishes a fixed host port, which independent workspaces would fight over'
            );
        }

        $checkout = rtrim($checkout, DIRECTORY_SEPARATOR);

        foreach ((array) data_get($container, 'Mounts', []) as $mount) {
            if (($mount['Type'] ?? null) !== 'bind') {
                continue;
            }

            $source = rtrim((string) ($mount['Source'] ?? ''), DIRECTORY_SEPARATOR);

            if ($source === $checkout || ($checkout !== '' && str_starts_with($source, $checkout.DIRECTORY_SEPARATOR))) {
                continue;
            }

            throw WorkspaceException::unsupportedEnvironment(sprintf(
                'it bind-mounts %s from the Factory host',
                preg_match('#(^|/)docker\.sock$#', $source) === 1 ? 'the Docker socket' : 'a directory outside the checkout',
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Readiness
    |--------------------------------------------------------------------------
    |
    | Lightweight and technology-independent, because the Factory does not know
    | what any repository is written in. Nothing here compiles anything, starts
    | a web server or runs a test suite: a Factory Request may deliberately
    | target an application whose tests fail, so test results must never gate
    | environment readiness.
    |
    */

    /**
     * Confirm that the environment can actually be worked in.
     *
     * @return array<int, string> The checks that passed, in order.
     *
     * @throws WorkspaceException
     */
    private function verifyReadiness(Workspace $workspace, string $configPath, string $containerWorkspaceFolder): array
    {
        $probe = fn (array $command): string => $this->readinessProbe($workspace, $configPath, $command);

        // Commands execute, Git is installed, and Git recognises the mounted
        // checkout as a repository. Three facts, one invocation.
        [$toplevel, $commit] = array_pad(explode("\n", $probe(['git', 'rev-parse', '--show-toplevel', 'HEAD'])), 2, '');

        $toplevel = trim($toplevel);
        $commit = trim($commit);

        if ($toplevel === '' || ! str_starts_with($toplevel, '/')) {
            throw WorkspaceException::readinessCheckFailed('Git does not recognise the mounted source checkout');
        }

        // The configured workspace folder has to be the checkout or something
        // inside it; a repository may legitimately point it at a subdirectory.
        if ($containerWorkspaceFolder !== $toplevel
            && ! str_starts_with($containerWorkspaceFolder, rtrim($toplevel, '/').'/')) {
            throw WorkspaceException::readinessCheckFailed(
                'the container workspace folder is not inside the acquired source checkout'
            );
        }

        if ($commit !== $workspace->commit) {
            throw WorkspaceException::readinessCheckFailed(
                'HEAD inside the container is not the source commit the workspace was acquired at'
            );
        }

        if ($probe(['git', 'rev-parse', '--abbrev-ref', 'HEAD']) !== $workspace->branch) {
            throw WorkspaceException::readinessCheckFailed(sprintf(
                'the Factory working branch [%s] is not checked out inside the container',
                $workspace->branch,
            ));
        }

        $this->verifyWritability($workspace, $configPath);

        return [
            'the development container is running',
            'commands execute inside it',
            'the source checkout is accessible and recognised by Git',
            'the development user can write to the source checkout',
            sprintf('the working branch [%s] is checked out', $workspace->branch),
            sprintf('HEAD is the source commit [%s]', substr($workspace->commit, 0, 12)),
        ];
    }

    /**
     * Confirm that the development user can write to the checkout.
     *
     * A file is created, read back and removed again, which is the only way to
     * establish this: the mount may be read-only, the development user's UID
     * may not own the checkout, and neither is visible from the host. The file
     * name is the workspace ULID, the shell receives it as a positional
     * parameter rather than interpolated into a script, and the host removes
     * any remains itself if the container somehow did not.
     *
     * @throws WorkspaceException
     */
    private function verifyWritability(Workspace $workspace, string $configPath): void
    {
        $probe = '.factory-write-check-'.$workspace->id;

        try {
            $written = $this->readinessProbe($workspace, $configPath, [
                'sh', '-c',
                'set -e; printf factory > "$1"; cat "$1"; rm -f "$1"; test ! -e "$1"',
                'sh', $probe,
            ]);

            if ($written !== 'factory') {
                throw WorkspaceException::readinessCheckFailed(
                    'the development user cannot write to the source checkout inside the container'
                );
            }
        } finally {
            // Belt and braces: the probe removes itself, and the host removes
            // it again in case the command failed between writing and removing.
            @unlink($workspace->repositoryPath.DIRECTORY_SEPARATOR.$probe);
        }
    }

    /**
     * Run one readiness command, requiring it to succeed.
     *
     * Readiness is the one place where a non-zero exit code *is* a failure:
     * these are the Factory's own commands, not the repository's work, and
     * none of them has a legitimate way to fail.
     *
     * @param  array<int, string>  $command
     *
     * @throws WorkspaceException
     */
    private function readinessProbe(Workspace $workspace, string $configPath, array $command): string
    {
        $result = $this->runInside(
            $workspace->id,
            $workspace->repositoryPath,
            $configPath,
            $this->idLabels($workspace),
            $command,
            $this->commandTimeout(),
        );

        if ($result->failed()) {
            throw WorkspaceException::readinessCheckFailed(sprintf(
                '"%s" could not be run inside the container',
                $command[0],
            ));
        }

        return trim($result->output);
    }

    /*
    |--------------------------------------------------------------------------
    | Executing development commands
    |--------------------------------------------------------------------------
    */

    /**
     * Run one command inside a prepared environment.
     *
     * The command is an argument array, never a string: nothing here reaches a
     * host shell, so no path, flag or filename can become an argument of its
     * own however it is spelled. It runs in the repository's configured
     * development workspace, as the development user, through the standard
     * "devcontainer exec" interface, against the exact environment identity
     * established during provisioning.
     *
     * A command that runs and exits non-zero is a result, returned as one.
     * Only a failure of the machinery — a missing CLI, an unreachable daemon,
     * an environment that is no longer there, an overrun timeout — is raised.
     * Nothing is retried.
     *
     * @param  array<int, string>  $command
     * @param  int|null  $timeout  Seconds; the configured command timeout when omitted.
     *
     * @throws WorkspaceException
     */
    public function execute(PreparedWorkspace $prepared, array $command, ?int $timeout = null): CommandResult
    {
        return $this->runInside(
            $prepared->workspaceId(),
            $prepared->repositoryPath(),
            $prepared->configPath,
            $prepared->idLabels,
            $command,
            $timeout ?? $this->commandTimeout(),
        );
    }

    /**
     * Run one command inside an environment named by its established identity.
     *
     * @param  array<string, string>  $idLabels
     * @param  array<int, string>  $command
     *
     * @throws WorkspaceException
     */
    private function runInside(
        string $workspaceId,
        string $repositoryPath,
        string $configPath,
        array $idLabels,
        array $command,
        int $timeout,
    ): CommandResult {
        if ($command === [] || array_values($command) !== $command) {
            throw WorkspaceException::invalidCommand();
        }

        foreach ($command as $argument) {
            if (! is_string($argument) || $argument === '') {
                throw WorkspaceException::invalidCommand();
            }
        }

        $invocation = ['devcontainer', 'exec',
            '--workspace-folder', $repositoryPath,
            '--config', $configPath,
        ];

        foreach ($idLabels as $name => $value) {
            $invocation[] = '--id-label';
            $invocation[] = $name.'='.$value;
        }

        $result = $this->run(
            [...$invocation, '--', ...$command],
            $workspaceId,
            $timeout,
            'A development command',
            'FACTORY_DEVCONTAINER_COMMAND_TIMEOUT',
        );

        if (! $result->successful()) {
            // The CLI reports its own failures on standard error before the
            // command has produced anything. Classified, as everywhere else,
            // from how it failed rather than quoted from what it said.
            $this->refuseUnreachableDocker($result);

            if ($result->output() === '' && preg_match(
                '/Dev container not found|Dev container config|is not running|No such container/i',
                $result->errorOutput(),
            ) === 1) {
                throw WorkspaceException::commandExecutionFailed(
                    'the development environment is no longer available'
                );
            }

            // A failure that says nothing at all is what the CLI reports when
            // Docker is not answering, and what a quiet command reports too.
            if (trim($result->output().$result->errorOutput()) === '') {
                $this->requireAnsweringDocker($workspaceId);
            }
        }

        return new CommandResult(
            command: $command,
            exitCode: (int) $result->exitCode(),
            output: $result->output(),
            errorOutput: $result->errorOutput(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Factory runtime operations inside a prepared container
    |--------------------------------------------------------------------------
    |
    | Everything above this point serves the repository's own development
    | environment: its definition, its lifecycle hooks, its development user.
    | The three operations below serve the *Factory's* own runtime directory
    | inside that environment — placing a verified executable there and running
    | it — and they exist here, rather than in a second container orchestration
    | system of their own, because this class is the Factory's one boundary to
    | Docker: the sanitised subprocess environment, the bounded timeouts, the
    | identity proof and the failure classification are all already here.
    |
    | They are deliberately narrow. There is no general "run anything as root"
    | entry point: each takes an established PreparedWorkspace, confirms the
    | container is still this workspace's before touching it, and addresses the
    | container by the identity Docker confirmed — never by an identifier a
    | caller supplied.
    |
    */

    /**
     * Confirm that this workspace's prepared container is still there, still
     * running and still this workspace's.
     *
     * A PreparedWorkspace is a record of a provisioning that happened, not a
     * promise that the container is up now. Anything that is about to install
     * into one, or execute in one, establishes that for itself — and this is
     * how.
     *
     * @return array<string, mixed> The container, as Docker describes it.
     *
     * @throws WorkspaceException
     */
    public function confirmPreparedContainer(PreparedWorkspace $prepared): array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $prepared->containerId) !== 1) {
            throw WorkspaceException::containerIdentityNotConfirmed('it names no usable container');
        }

        $container = $this->inspectContainer($prepared->workspaceId(), $prepared->containerId);

        $this->confirmContainer($prepared->workspace, $container);

        if ((string) data_get($container, 'Id', '') !== $prepared->containerId) {
            throw WorkspaceException::containerIdentityNotConfirmed(
                'Docker describes a different container under that identifier'
            );
        }

        return $container;
    }

    /**
     * Copy one host file into one path inside this workspace's container.
     *
     * "docker cp" rather than anything the repository participates in: the
     * source is a file the Factory itself verified, and the destination is a
     * Factory-owned path inside the container. Nothing is copied out, and
     * nothing in the repository checkout is read or written.
     *
     * @throws WorkspaceException
     */
    public function copyInto(PreparedWorkspace $prepared, string $hostPath, string $containerPath, ?int $timeout = null): void
    {
        if (! is_file($hostPath)) {
            throw WorkspaceException::commandExecutionFailed('the host file to transfer does not exist');
        }

        if (! str_starts_with($containerPath, '/')) {
            throw WorkspaceException::invalidCommand();
        }

        $result = $this->run(
            ['docker', 'cp', '--follow-link=false', '--archive=false', $hostPath, $prepared->containerId.':'.$containerPath],
            $prepared->workspaceId(),
            $timeout ?? $this->commandTimeout(),
            'A file transfer into the development container',
            'FACTORY_DEVCONTAINER_COMMAND_TIMEOUT',
        );

        if (! $result->successful()) {
            $this->refuseUnreachableDocker($result);

            throw WorkspaceException::commandExecutionFailed(
                'a file could not be transferred into the development container'
            );
        }
    }

    /**
     * Run one command in this workspace's container as root.
     *
     * Root inside a container the Factory provisioned is a Docker-daemon
     * privilege the Factory already holds; it is not a change to the
     * repository's Development Environment Contract, and it is not how ordinary
     * work runs. Callers use it for one thing: placing a Factory-owned
     * executable in a Factory-owned directory, with Factory-owned ownership and
     * permissions.
     *
     * @param  array<int, string>  $command
     *
     * @throws WorkspaceException
     */
    public function executeAsRoot(PreparedWorkspace $prepared, array $command, ?int $timeout = null): CommandResult
    {
        return $this->dockerExec($prepared, 'root', $command, [], $timeout);
    }

    /**
     * Run one command in this workspace's container as its development user.
     *
     * The user is the one the Dev Container CLI reported at provisioning, which
     * is the repository's own; nothing here chooses, creates or changes it.
     * Environment variables are passed by name only — the value travels in this
     * process's own environment and never appears in a command line, on the
     * host or in Docker's.
     *
     * Cleared names are the other half of that. "docker exec" inherits the
     * container's *own* environment, so a variable the container already has —
     * an ambient provider key, an ambient OpenCode configuration path — is not
     * absent merely because the Factory did not set it. Naming one here
     * removes it from the command's environment with "env -u", so nothing
     * about it is read from the host and a cleared name can never forward
     * one. It is removed rather than blanked on purpose: an empty value is not
     * the absence of a value, and v2.7.0 proved it — an empty OPENCODE_DB made
     * the runtime create an unusable data directory and fail to open its own
     * database.
     *
     * Settings are the third kind, and the distinction is load-bearing: a
     * variable passed by name is taken from *this* process's environment,
     * which means a variable the Docker client itself reads — HOME, PATH, an
     * XDG path — cannot be delivered that way without re-pointing the client
     * and breaking it. Those are non-secret by definition, so they are given
     * inline as "--env NAME=value", where they appear in the host process
     * table; that is acceptable for a state directory and never acceptable for
     * a credential.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $environment  Secrets: delivered by name, value from this process.
     * @param  array<int, string>  $cleared  Variable names to unset for the command.
     * @param  array<string, string>  $settings  Non-secret values, delivered inline.
     *
     * @throws WorkspaceException
     */
    public function executeAsDevelopmentUser(
        PreparedWorkspace $prepared,
        array $command,
        array $environment = [],
        ?int $timeout = null,
        array $cleared = [],
        array $settings = [],
        ?string $input = null,
    ): CommandResult {
        if ($prepared->remoteUser === '') {
            throw WorkspaceException::commandExecutionFailed('the prepared environment records no development user');
        }

        return $this->dockerExec($prepared, $prepared->remoteUser, $command, $environment, $timeout, $cleared, $settings, $input);
    }

    /**
     * Start one long-running command in this workspace's container as its
     * development user, and return the running process rather than its result.
     *
     * The same delivery rules as executeAsDevelopmentUser(), and the same
     * argument validation: this is that method with the waiting taken out, so
     * nothing about how a secret travels changes because the output is read
     * incrementally instead of all at once.
     *
     * No timeout is imposed on the subprocess. A stream has no natural length,
     * and a deadline that cannot distinguish "quiet" from "gone" would end an
     * invocation's event feed in the middle of a long tool call. Bounding the
     * wait is the caller's business, and the caller is the only thing that
     * knows what it is waiting for.
     *
     * The returned handle is the *host-side* client. Killing it does not stop
     * the process inside the container — that was measured, not assumed — so a
     * caller that starts something here owns terminating it in the container
     * too.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $environment  Secrets: delivered by name, value from this process.
     * @param  array<int, string>  $cleared  Variable names to unset for the command.
     * @param  array<string, string>  $settings  Non-secret values, delivered inline.
     *
     * @throws WorkspaceException
     */
    public function streamAsDevelopmentUser(
        PreparedWorkspace $prepared,
        array $command,
        array $environment = [],
        array $cleared = [],
        array $settings = [],
    ): InvokedProcess {
        if ($prepared->remoteUser === '') {
            throw WorkspaceException::commandExecutionFailed('the prepared environment records no development user');
        }

        $invocation = $this->dockerInvocation(
            $prepared,
            $prepared->remoteUser,
            $command,
            $environment,
            $cleared,
            $settings,
        );

        try {
            // An argument list, not a command string: nothing here reaches a
            // shell. And a handle that retains nothing: what a stream carries
            // is engineering content, and it is read once by its consumer.
            return new StreamedProcess(
                Process::env($this->environment($prepared->workspaceId(), $environment)),
                $invocation['invocation'],
            );
        } catch (Throwable) {
            throw WorkspaceException::dockerMissing();
        }
    }

    /**
     * One "docker exec" against this workspace's container, as one user.
     *
     * Addressed to the container by its confirmed ID rather than through
     * "devcontainer exec", because these operations are the Factory's own and
     * must not run the repository's lifecycle hooks, probe its login shell or
     * depend on its working directory.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $environment
     * @param  array<int, string>  $cleared
     * @param  array<string, string>  $settings
     *
     * @throws WorkspaceException
     */
    private function dockerExec(
        PreparedWorkspace $prepared,
        string $user,
        array $command,
        array $environment,
        ?int $timeout,
        array $cleared = [],
        array $settings = [],
        ?string $input = null,
    ): CommandResult {
        $invocation = $this->dockerInvocation($prepared, $user, $command, $environment, $cleared, $settings, $input !== null);

        $result = $this->run(
            $invocation['invocation'],
            $prepared->workspaceId(),
            $timeout ?? $this->commandTimeout(),
            'A command in the development container',
            'FACTORY_DEVCONTAINER_COMMAND_TIMEOUT',
            extraEnvironment: $environment,
            input: $input,
        );

        if (! $result->successful()) {
            $this->refuseUnreachableDocker($result);

            if (preg_match('/No such container|is not running|is paused/i', $result->errorOutput()) === 1) {
                throw WorkspaceException::commandExecutionFailed('the development environment is no longer available');
            }
        }

        return new CommandResult(
            command: $invocation['command'],
            exitCode: (int) $result->exitCode(),
            output: $result->output(),
            errorOutput: $result->errorOutput(),
        );
    }

    /**
     * The validated "docker exec" argument list for one command, as one user.
     *
     * Shared by the waiting and the streaming paths so that the three delivery
     * channels — named secrets, cleared names, inline settings — are decided in
     * exactly one place. A second implementation of this is a second set of
     * rules about where a credential may appear, and there is only ever one.
     *
     * @param  array<int, string>  $command
     * @param  array<string, string>  $environment
     * @param  array<int, string>  $cleared
     * @param  array<string, string>  $settings
     * @return array{invocation: array<int, string>, command: array<int, string>}
     *
     * @throws WorkspaceException
     */
    private function dockerInvocation(
        PreparedWorkspace $prepared,
        string $user,
        array $command,
        array $environment,
        array $cleared = [],
        array $settings = [],
        bool $interactive = false,
    ): array {
        if ($command === [] || array_values($command) !== $command) {
            throw WorkspaceException::invalidCommand();
        }

        foreach ($command as $argument) {
            if (! is_string($argument) || $argument === '') {
                throw WorkspaceException::invalidCommand();
            }
        }

        if (preg_match('/^[a-z_][a-z0-9_-]*$/', $user) !== 1) {
            throw WorkspaceException::commandExecutionFailed('the user to run as is not a usable user name');
        }

        $invocation = ['docker', 'exec', '--user', $user];

        // Standard input is only attached when there is something to write to
        // it. A command given "-i" with nothing to read would wait on a pipe
        // the Factory never writes to.
        if ($interactive) {
            $invocation[] = '--interactive';
        }

        foreach (array_keys($environment) as $name) {
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $name) !== 1 || in_array($name, self::NEVER, true)) {
                throw WorkspaceException::invalidCommand();
            }

            // The bare form: Docker takes the value from this process's own
            // environment, so it is in no argument list anywhere.
            $invocation[] = '--env';
            $invocation[] = (string) $name;
        }

        $unset = [];

        foreach ($cleared as $name) {
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $name) !== 1
                || array_key_exists($name, $environment)
                || array_key_exists($name, $settings)
                || in_array($name, self::ESSENTIAL, true)) {
                throw WorkspaceException::invalidCommand();
            }

            $unset[] = '-u';
            $unset[] = (string) $name;
        }

        foreach ($settings as $name => $value) {
            // Inline, and therefore in the host process table. Nothing secret
            // may be delivered this way: a prohibited name is refused outright,
            // and so is anything that is not a plain single-line value.
            if (preg_match('/^[A-Z][A-Z0-9_]*$/', (string) $name) !== 1
                || in_array($name, self::NEVER, true)
                || array_key_exists($name, $environment)
                || ! is_string($value)
                || preg_match('/[\x00-\x1f]/', $value) === 1) {
                throw WorkspaceException::invalidCommand();
            }

            $invocation[] = '--env';
            $invocation[] = $name.'='.$value;
        }

        // Cleared variables are *unset* for the command, not blanked: an empty
        // value is not the absence of a value, and at least one OPENCODE_*
        // variable is actively broken by one — an empty OPENCODE_DB made
        // v2.7.0 create its data directory unusable and fail to open its own
        // database. "env -u" removes them, and puts only names in the
        // argument list.
        if ($unset !== []) {
            $command = ['env', ...$unset, '--', ...$command];
        }

        return [
            'invocation' => [...$invocation, $prepared->containerId, ...$command],
            'command' => $command,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Releasing the environment
    |--------------------------------------------------------------------------
    |
    | The checkout and the environment are separate lifecycle concerns. Release
    | removes containers and nothing else that belongs to the workspace: the
    | source, the working branch, local commits and every file the environment
    | generated stay exactly where they are, and the workspace directory is
    | never deleted.
    |
    */

    /**
     * Release the development environment belonging to one workspace.
     *
     * Addressed by workspace ID, because releasing happens in a different
     * Artisan invocation from provisioning and there is no workspace database
     * to look anything up in. The ID resolves to a path under the configured
     * root, and the path and the identity label together are what prove which
     * Docker resources may be touched. No host path and no container ID is
     * accepted from a caller as a substitute for that.
     *
     * Releasing an environment that is already gone removes nothing and is not
     * a failure, which is what makes repeated release safe.
     *
     * @throws WorkspaceException
     */
    public function release(string $workspaceId): EnvironmentRelease
    {
        if (! Workspace::isWorkspaceId($workspaceId)) {
            throw WorkspaceException::unknownWorkspace($workspaceId);
        }

        $path = Workspace::root().DIRECTORY_SEPARATOR.$workspaceId;
        $repositoryPath = $path.DIRECTORY_SEPARATOR.'repository';

        if (! is_dir($repositoryPath)) {
            throw WorkspaceException::unknownWorkspace($workspaceId);
        }

        try {
            return $this->releaseResources($workspaceId, $repositoryPath);
        } catch (WorkspaceException $e) {
            throw $e->during('release')->inWorkspace($workspaceId, $path, $repositoryPath);
        }
    }

    /**
     * Find, verify and remove this workspace's container resources.
     *
     * @throws WorkspaceException
     */
    private function releaseResources(string $workspaceId, string $repositoryPath): EnvironmentRelease
    {
        $containers = [];
        $volumes = [];
        $networks = [];
        $retained = [];

        $candidates = $this->containersLabelled($workspaceId, self::WORKSPACE_LABEL.'='.$workspaceId);
        $projects = [];

        foreach ($candidates as $candidate) {
            $container = $this->inspectContainer($workspaceId, $candidate);
            $labels = (array) data_get($container, 'Config.Labels', []);

            // Ownership is proven twice over, and a candidate that cannot
            // satisfy both is preserved rather than removed.
            if (($labels[self::WORKSPACE_LABEL] ?? null) !== $workspaceId
                || ($labels[self::FOLDER_LABEL] ?? null) !== $repositoryPath) {
                $retained[] = sprintf('container %s — its labels do not prove it belongs to this workspace', substr($candidate, 0, 12));

                continue;
            }

            $mounted = [];

            foreach ((array) data_get($container, 'Mounts', []) as $mount) {
                if (($mount['Type'] ?? null) === 'volume' && ($mount['Name'] ?? '') !== '') {
                    $mounted[] = (string) $mount['Name'];
                }
            }

            $project = (string) ($labels[self::COMPOSE_PROJECT_LABEL] ?? '');

            if ($project !== '') {
                $projects[$project] = true;
            }

            $this->removeContainer($workspaceId, $candidate);
            $containers[] = $candidate;

            [$removed, $survived] = $this->classifyVolumes($workspaceId, $mounted);

            $volumes = [...$volumes, ...$removed];
            $retained = [...$retained, ...$survived];
        }

        foreach (array_keys($projects) as $project) {
            [$composeContainers, $composeNetworks, $composeVolumes, $composeRetained] =
                $this->releaseComposeProject($workspaceId, (string) $project, $containers);

            $containers = [...$containers, ...$composeContainers];
            $networks = [...$networks, ...$composeNetworks];
            $volumes = [...$volumes, ...$composeVolumes];
            $retained = [...$retained, ...$composeRetained];
        }

        return new EnvironmentRelease(
            workspaceId: $workspaceId,
            containers: $containers,
            networks: $networks,
            volumes: $volumes,
            retained: array_values(array_unique($retained)),
        );
    }

    /**
     * Sort the volumes a removed container mounted into gone and still there.
     *
     * Asked of Docker afterwards rather than decided beforehand, because the
     * question is not what kind of volume a mount names — container inspection
     * does not say — but what actually happened to it. Removing a container
     * with "--volumes" removes its *anonymous* volumes, which exist for one
     * container and can therefore be removed with it; a named volume survives,
     * because something else may be using it and exclusive use by this
     * workspace cannot be established.
     *
     * So each volume is looked up after the removal. One that is gone was
     * disposable and went with its container; one that is still there is
     * reported, accurately, as an unused volume left behind — not as something
     * still running, and not as something this release will delete on the
     * strength of its name.
     *
     * @param  array<int, string>  $names
     * @return array{0: array<int, string>, 1: array<int, string>}
     *
     * @throws WorkspaceException
     */
    private function classifyVolumes(string $workspaceId, array $names): array
    {
        $removed = [];
        $retained = [];

        foreach (array_unique($names) as $name) {
            $this->docker($workspaceId, ['docker', 'volume', 'inspect', $name])->successful()
                ? $retained[] = sprintf(
                    'volume %s — it is a named volume, it is no longer in use by this workspace, and exclusive use by '
                        .'it cannot be established, so nothing removed it',
                    $name,
                )
                : $removed[] = $name;
        }

        return [$removed, $retained];
    }

    /**
     * Remove the rest of a Docker Compose environment.
     *
     * A Compose-based definition has supporting services, a project network
     * and possibly project volumes beyond the one container the Dev Container
     * CLI attaches to. The project name is the Factory's own — it is derived
     * from the workspace ULID and forced through COMPOSE_PROJECT_NAME — so a
     * resource carrying that project label belongs to this workspace and to no
     * other. That is an exact match on a unique identity, not a name prefix.
     *
     * A supporting service therefore needs no Factory label of its own —
     * Compose writes its own labels and the CLI's identity labels do not reach
     * it — but the project label is re-read from the container itself rather
     * than taken on trust from the filter that found it.
     *
     * @param  array<int, string>  $alreadyRemoved
     * @return array{0: array<int, string>, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>}
     *
     * @throws WorkspaceException
     */
    private function releaseComposeProject(
        string $workspaceId,
        string $project,
        array $alreadyRemoved,
    ): array {
        if ($project !== self::composeProject($workspaceId)) {
            return [[], [], [], [sprintf(
                'Docker Compose project %s — it is not the project this workspace provisions under, so nothing in it was removed',
                $project,
            )]];
        }

        $containers = [];
        $retained = [];

        foreach ($this->containersLabelled($workspaceId, self::COMPOSE_PROJECT_LABEL.'='.$project) as $candidate) {
            if (in_array($candidate, $alreadyRemoved, true)) {
                continue;
            }

            $container = $this->inspectContainer($workspaceId, $candidate);
            $labels = (array) data_get($container, 'Config.Labels', []);

            if (($labels[self::COMPOSE_PROJECT_LABEL] ?? null) !== $project) {
                $retained[] = sprintf(
                    'container %s — it does not itself claim this workspace\'s Compose project',
                    substr($candidate, 0, 12),
                );

                continue;
            }

            $this->removeContainer($workspaceId, $candidate);
            $containers[] = $candidate;
        }

        $networks = [];

        foreach ($this->list($workspaceId, ['docker', 'network', 'ls', '--quiet', '--no-trunc',
            '--filter', 'label='.self::COMPOSE_PROJECT_LABEL.'='.$project]) as $network) {
            $result = $this->docker($workspaceId, ['docker', 'network', 'rm', $network]);

            $result->successful()
                ? $networks[] = $network
                : $retained[] = sprintf('network %s — it could not be removed, and may still be in use', substr($network, 0, 12));
        }

        $volumes = [];

        foreach ($this->list($workspaceId, ['docker', 'volume', 'ls', '--quiet',
            '--filter', 'label='.self::COMPOSE_PROJECT_LABEL.'='.$project]) as $volume) {
            $result = $this->docker($workspaceId, ['docker', 'volume', 'rm', $volume]);

            $result->successful()
                ? $volumes[] = $volume
                : $retained[] = sprintf('volume %s — it could not be removed, and may still be in use', $volume);
        }

        return [$containers, $networks, $volumes, $retained];
    }

    /**
     * Stop a container and remove it, with its anonymous volumes.
     *
     * Stopped first, so a supporting service gets the chance to shut down
     * cleanly. "--volumes" removes the container's *anonymous* volumes only;
     * those exist for one container and nothing else can be using them. Named
     * volumes are deliberately untouched.
     *
     * @throws WorkspaceException
     */
    private function removeContainer(string $workspaceId, string $containerId): void
    {
        // A container that is already stopped makes this fail, which is fine:
        // the removal below is what has to succeed.
        $this->docker($workspaceId, ['docker', 'stop', '--time', '10', $containerId]);

        $removed = $this->docker($workspaceId, ['docker', 'rm', '--volumes', $containerId]);

        if (! $removed->successful()) {
            throw WorkspaceException::releaseFailed(sprintf(
                'the container %s could not be removed',
                substr($containerId, 0, 12),
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Talking to Docker
    |--------------------------------------------------------------------------
    */

    /**
     * Every container carrying one label, running or not.
     *
     * @return array<int, string>
     *
     * @throws WorkspaceException
     */
    private function containersLabelled(string $workspaceId, string $label): array
    {
        return $this->list($workspaceId, [
            'docker', 'ps', '--all', '--quiet', '--no-trunc', '--filter', 'label='.$label,
        ]);
    }

    /**
     * One container, as Docker describes it.
     *
     * @return array<string, mixed>
     *
     * @throws WorkspaceException
     */
    private function inspectContainer(string $workspaceId, string $containerId): array
    {
        $result = $this->docker($workspaceId, [
            'docker', 'inspect', '--type', 'container', '--format', '{{json .}}', $containerId,
        ]);

        if (! $result->successful()) {
            $this->refuseUnreachableDocker($result);

            throw WorkspaceException::containerIdentityNotConfirmed(sprintf(
                'Docker does not know a container %s',
                substr($containerId, 0, 12),
            ));
        }

        $container = json_decode(trim($this->lastLine($result->output())), true);

        if (! is_array($container)) {
            throw WorkspaceException::containerIdentityNotConfirmed('Docker returned no usable description of it');
        }

        return $container;
    }

    /**
     * The non-empty lines one Docker listing printed.
     *
     * @param  array<int, string>  $command
     * @return array<int, string>
     *
     * @throws WorkspaceException
     */
    private function list(string $workspaceId, array $command): array
    {
        $result = $this->docker($workspaceId, $command);

        if (! $result->successful()) {
            $this->refuseUnreachableDocker($result);

            throw WorkspaceException::releaseFailed('Docker could not be asked which resources exist');
        }

        return array_values(array_filter(array_map(trim(...), explode("\n", $result->output()))));
    }

    /**
     * Run one Docker CLI command.
     *
     * @param  array<int, string>  $command
     *
     * @throws WorkspaceException
     */
    private function docker(string $workspaceId, array $command): ProcessResult
    {
        return $this->run(
            $command,
            $workspaceId,
            $this->releaseTimeout(),
            'A Docker command',
            'FACTORY_DEVCONTAINER_RELEASE_TIMEOUT',
        );
    }

    /**
     * Fail with the one explanation an operator can act on, when Docker itself
     * is the problem.
     *
     * @throws WorkspaceException
     */
    private function refuseUnreachableDocker(ProcessResult $result): void
    {
        $output = $result->output().$result->errorOutput();

        if (preg_match(
            '/Cannot connect to the Docker daemon|Is the docker daemon running|docker daemon is not running'
                .'|permission denied while trying to connect to the Docker daemon|dial unix.*docker\.sock/i',
            $output,
        ) === 1) {
            throw WorkspaceException::dockerDaemonUnavailable();
        }
    }

    /**
     * Ask Docker itself whether it is there, after the Dev Container CLI failed.
     *
     * The CLI needs Docker even to read a definition, and when Docker does not
     * answer it exits without saying so: what it prints is identical to what a
     * malformed definition produces. Blaming the repository for that sends an
     * operator to the wrong place, so the one party that knows is asked. It is
     * only asked once something has already failed.
     *
     * @throws WorkspaceException
     */
    private function requireAnsweringDocker(string $workspaceId): void
    {
        $result = $this->docker($workspaceId, ['docker', 'version', '--format', '{{.Server.Version}}']);

        if (! $result->successful()) {
            throw WorkspaceException::dockerDaemonUnavailable();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Running subprocesses
    |--------------------------------------------------------------------------
    */

    /**
     * Run one Dev Container CLI or Docker subprocess under a bounded timeout.
     *
     * @param  array<int, string>  $command
     * @param  string  $setting  The environment variable that bounds this operation.
     * @param  Workspace|null  $workspace  Supplied when failed output is worth keeping on disk.
     * @param  array<string, string>  $extraEnvironment  Variables this one operation needs; see environment().
     *
     * @throws WorkspaceException
     */
    private function run(
        array $command,
        string $workspaceId,
        int $timeout,
        string $operation,
        string $setting,
        ?Workspace $workspace = null,
        array $extraEnvironment = [],
        ?string $input = null,
    ): ProcessResult {
        try {
            $pending = Process::env($this->environment($workspaceId, $extraEnvironment))
                ->timeout($timeout);

            $result = ($input === null ? $pending : $pending->input($input))
                // An argument list, not a command string: nothing here reaches
                // a shell.
                ->run($command);
        } catch (ProcessTimedOutException) {
            throw WorkspaceException::operationTimedOut($operation, $timeout, $setting);
        } catch (Throwable) {
            throw $command[0] === 'docker'
                ? WorkspaceException::dockerMissing()
                : WorkspaceException::devContainerCliMissing();
        }

        if ($workspace !== null && ! $result->successful()) {
            $this->retainDiagnostics($workspace, $result);
        }

        return $result;
    }

    /**
     * The environment one Dev Container or Docker subprocess runs with.
     *
     * Values of false are removals. The inherited environment is the Factory's
     * own, and the Factory's own holds a repository PAT in flight, an AI
     * provider key, the application encryption key, the intake secret and the
     * database credentials. None of that has any business near a container
     * built from repository-controlled instructions, and a definition can ask
     * for a host variable by name through "${localEnv:…}", so what is not
     * needed is not merely unused — it is taken away.
     *
     * COMPOSE_PROJECT_NAME is the one thing added. The Dev Container CLI would
     * otherwise derive a Compose project name from the workspace folder's
     * basename, which is "repository" for every workspace the Factory
     * allocates, so two workspaces of the same project would silently share a
     * Compose project, its networks and its volumes.
     *
     * Extra variables are the one exception, and a narrow one: a Factory
     * runtime operation inside a prepared container may need a variable of its
     * own — OPENCODE_DISABLE_AUTOUPDATE, say — delivered to "docker exec" by
     * name. They are added after the sweep and can never reintroduce anything
     * from NEVER, which dockerExec() refuses outright.
     *
     * Cleared variables are not here at all, and deliberately so: they are
     * removed from the *container* command with "env -u", so nothing about
     * them touches this process's environment and there is no path by which a
     * host value could travel with one. Clearing ANTHROPIC_API_KEY sends
     * nothing, and must not be mistaken for forwarding it.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string|false>
     */
    private function environment(string $workspaceId, array $extra = []): array
    {
        $environment = [];

        // Symfony composes a subprocess environment from $_ENV, $_SERVER and
        // getenv(); every name in any of them that is not needed is removed by
        // name, because there is no "start from empty" to ask for.
        foreach (array_keys(array_merge(getenv(), $_ENV, $_SERVER)) as $name) {
            if (is_string($name) && ! in_array($name, self::INHERITED, true)) {
                $environment[$name] = false;
            }
        }

        foreach (self::NEVER as $name) {
            $environment[$name] = false;
        }

        return array_merge($environment, [
            // Nothing may stop to ask a human: these run under queue workers.
            'DEBIAN_FRONTEND' => 'noninteractive',
            'DOCKER_CLI_HINTS' => 'false',
            'NO_COLOR' => '1',

            // One Compose project per workspace, never one per directory name.
            'COMPOSE_PROJECT_NAME' => self::composeProject($workspaceId),
        ], array_diff_key($extra, array_flip(self::NEVER)));
    }

    /*
    |--------------------------------------------------------------------------
    | Identity
    |--------------------------------------------------------------------------
    */

    /**
     * The Dev Container CLI identity of one workspace's environment.
     *
     * Two labels, both unique to one workspace: the Factory's own, and the one
     * the CLI would have inferred from the workspace folder. Passing any
     * "--id-label" replaces the inferred ones, so the second is supplied
     * explicitly rather than lost.
     *
     * @return array<string, string>
     */
    private function idLabels(Workspace $workspace): array
    {
        return [
            self::WORKSPACE_LABEL => $workspace->id,
            self::FOLDER_LABEL => $workspace->repositoryPath,
        ];
    }

    /**
     * The Docker Compose project name one workspace provisions under.
     *
     * Compose lowercases project names and strips everything outside
     * "[a-z0-9_-]", so this is given in a form that survives that unchanged
     * and still contains the whole workspace ULID.
     */
    public static function composeProject(string $workspaceId): string
    {
        return 'factory-'.strtolower($workspaceId);
    }

    /*
    |--------------------------------------------------------------------------
    | Diagnostics
    |--------------------------------------------------------------------------
    */

    /**
     * Keep what a failed provisioning printed, where an operator can read it.
     *
     * Discarding every byte a build produced makes troubleshooting a container
     * build impossible, and forwarding it into application logs or an API
     * response publishes whatever the repository's own build echoed. So it is
     * written to a file inside the failed workspace — outside the checkout,
     * mode 0600 — and only the path is ever reported. No Factory credential
     * can appear in it: none is in the environment these commands run with.
     */
    private function retainDiagnostics(Workspace $workspace, ProcessResult $result): void
    {
        $directory = $workspace->path.DIRECTORY_SEPARATOR.'diagnostics';

        if (! is_dir($directory) && ! @mkdir($directory, 0o700) && ! is_dir($directory)) {
            return;
        }

        $path = $directory.DIRECTORY_SEPARATOR.'provision-'.date('Ymd-His').'.log';

        // Bounded: a failing build can print megabytes, and the tail is the
        // part that says why.
        $output = $result->output()."\n".$result->errorOutput();
        $output = strlen($output) > 262144 ? substr($output, -262144) : $output;

        if (@file_put_contents($path, $output) !== false) {
            @chmod($path, 0o600);

            $this->diagnosticsPath = $path;
        }
    }

    public function diagnosticsPath(): ?string
    {
        return $this->diagnosticsPath;
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /** The last non-empty line of a command's output. */
    private function lastLine(string $output): string
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $output)), fn ($line) => $line !== ''));

        return $lines === [] ? '' : end($lines);
    }

    /** Seconds provisioning a development environment may take. */
    private function provisionTimeout(): int
    {
        return (int) config('factory.devcontainer.provision_timeout');
    }

    /** Seconds one development command may take. */
    private function commandTimeout(): int
    {
        return (int) config('factory.devcontainer.command_timeout');
    }

    /** Seconds one Docker inspection, stop or removal may take. */
    private function releaseTimeout(): int
    {
        return (int) config('factory.devcontainer.release_timeout');
    }
}
