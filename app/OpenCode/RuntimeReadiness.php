<?php

namespace App\OpenCode;

use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Whether a running Factory-owned OpenCode server has resolved the
 * configuration the Factory installed, and is therefore ready to be given
 * engineering work.
 *
 * ## The question, and why `/api/info` is not it
 *
 * The feasibility study measured one server answering `GET /api/info` with 200
 * at t=44 ms, reporting `{"code":"service_starting"}` from
 * `GET /api/model/default` at t=995 ms, and not listing the Factory's own
 * provider in `GET /api/provider` until t=4457 ms. Provider resolution
 * completed between 1.4 s and 8.2 s across runs. **A readiness check that
 * stops at `/api/info` submits prompts to a runtime with no providers**, so
 * this one asks the runtime what it actually resolved and compares that
 * against what was installed.
 *
 * ## Native OpenCode is the authority
 *
 * Every fact here comes from the runtime's own read-only API operations —
 * `/api/info`, `/api/provider`, `/api/model`, `/api/model/default`,
 * `/api/agent`, `/api/agent/{id}`, `/api/config`, `/api/mcp`,
 * `/api/integration`, `/api/skill` and `/api/command`. The Factory's own
 * configuration validator is not extended into a second implementation of
 * OpenCode's resolution: it supplies the *intent* (which providers, models,
 * variants and agents were installed, at which endpoints) and the runtime
 * supplies the *result*. Where they disagree the runtime is right about what
 * is running, and the Factory refuses the server rather than arguing with it.
 *
 * Only named fields are read out of those answers, by EffectiveConfiguration,
 * and the bodies are dropped. That is not tidiness: the study found the
 * resolved provider API key in `GET /api/provider` and in
 * `GET /api/model/default`, so a readiness check that carried, logged or
 * digested a response body would publish an engineering credential as a side
 * effect of asking whether the runtime had started.
 *
 * ## Temporary versus permanent, which is the hard part
 *
 * Initialisation and misconfiguration look identical if you only look once: a
 * provider that has not resolved *yet* and a provider that will never resolve
 * are the same empty list. Two rules separate them.
 *
 * **Initialisation is a stage, and it has an observable end.** While a
 * required provider is absent or the default model still reports
 * `service_starting`, the runtime is initialising and nothing else is asked
 * about — those absences are the *only* finding, and they resolve or they time
 * out. Once every required provider has resolved and the default model has
 * answered, initialisation is over, and an absence found after that is a
 * configuration failure rather than a slow start.
 *
 * **A configuration finding is confirmed before it is reported.** A missing
 * model, variant or agent is observed a second time, a poll later, before it
 * becomes a mismatch. Agent and model resolution ordering relative to provider
 * resolution was never measured, and the cost of being wrong — rejecting a
 * server that was one tick away from ready — is higher than the second this
 * costs. Findings that are *presences* rather than absences are not
 * confirmation-gated: an unapproved provider, a connected MCP server or a
 * project configuration source that has been loaded cannot un-happen, and
 * waiting to see whether it goes away would be waiting for nothing.
 *
 * ## What it does not do
 *
 * It starts nothing, restarts nothing, repairs nothing and reconfigures
 * nothing. It creates no session, submits no prompt and invokes no model, so
 * **no readiness check can cost money**. And it establishes resolution, not
 * authentication: that a provider resolved at its configured endpoint says
 * nothing about whether the credential behind it is accepted or whether the
 * model will execute anything. That remains unestablished until the first real
 * invocation, deliberately.
 */
class RuntimeReadiness
{
    public function __construct(
        private readonly OpenCodeConfiguration $configuration,
        private readonly OpenCodeTransport $transport,
    ) {}

    /**
     * Establish, within a deadline, whether one running server is ready for
     * engineering work.
     *
     * Bounded in every direction: each request has the transport's own
     * deadline, the wait has a configured ceiling, nothing retries a failure
     * and nothing waits behind another process. A runtime or transport failure
     * ends it immediately rather than being retried until the deadline — a
     * server that has stopped answering will not start answering again, and the
     * lifecycle, not this, is what owns the process.
     *
     * @param  string|null  $agent  The selected primary agent, or null for every declared agent.
     * @param  PublishingGrant|null  $publishing  The permission this server was started with, which its configuration includes.
     */
    public function verify(
        PreparedWorkspace $prepared,
        RunningServer $running,
        ?string $agent = null,
        ?PublishingGrant $publishing = null,
    ): ServerReadiness {
        $startedAt = hrtime(true);
        $attempts = 0;
        $effective = EffectiveConfiguration::none();

        try {
            $approved = $this->configuration->approved($publishing, $agent);

            if ($agent !== null && ! in_array($agent, $approved->agentIdsInMode('primary'), true)) {
                throw OpenCodeException::unknownPrimaryAgent($agent, $approved->agentIdsInMode('primary'));
            }

            $installed = $this->reconcileInstalledConfiguration($approved, $running);

            if ($installed['findings'] !== []) {
                return $this->outcome(
                    $running, ServerReadiness::MISMATCH, $effective,
                    $installed['checks'], $installed['findings'], $attempts, $startedAt,
                );
            }

            $deadline = $this->timeout();
            $previous = null;

            while (true) {
                $attempts++;

                $observation = $this->observe($prepared, $running, $approved, $agent);
                $effective = $observation['effective'];
                $checks = [...$installed['checks'], ...$observation['checks']];

                if ($observation['failures'] !== []) {
                    return $this->outcome(
                        $running, ServerReadiness::FAILED, $effective,
                        $checks, $observation['failures'], $attempts, $startedAt,
                        failure: 'server_identity_mismatch',
                    );
                }

                // A presence nothing will take back: it is reported now,
                // whatever stage initialisation is at.
                if ($observation['enabled'] !== []) {
                    return $this->outcome(
                        $running, ServerReadiness::MISMATCH, $effective,
                        $checks, $observation['enabled'], $attempts, $startedAt,
                    );
                }

                if ($observation['pending'] !== []) {
                    if ($this->elapsedSeconds($startedAt) >= $deadline) {
                        return $this->outcome(
                            $running, ServerReadiness::TIMEOUT, $effective,
                            $checks, $observation['pending'], $attempts, $startedAt,
                        );
                    }

                    sleep(1);

                    continue;
                }

                if ($observation['findings'] !== []) {
                    // Initialisation is over, so this is a configuration
                    // failure rather than a slow start — confirmed once before
                    // it is reported, and reported unconfirmed if the deadline
                    // arrives first, because waiting longer for a finished
                    // runtime establishes nothing.
                    if ($previous === $observation['findings'] || $this->elapsedSeconds($startedAt) >= $deadline) {
                        return $this->outcome(
                            $running, ServerReadiness::MISMATCH, $effective,
                            $checks, $observation['findings'], $attempts, $startedAt,
                        );
                    }

                    $previous = $observation['findings'];

                    sleep(1);

                    continue;
                }

                return $this->outcome(
                    $running, ServerReadiness::READY, $effective, $checks, [], $attempts, $startedAt,
                );
            }
        } catch (OpenCodeException $e) {
            return $this->outcome(
                $running, ServerReadiness::FAILED, $effective, [], [$e->getMessage()], $attempts, $startedAt,
                failure: $e->type,
            );
        } catch (WorkspaceException $e) {
            return $this->outcome(
                $running, ServerReadiness::FAILED, $effective, [], [$e->getMessage()], $attempts, $startedAt,
                failure: $e->type,
            );
        }
    }

    /**
     * Ask once, and report what is true now.
     *
     * The same verification without the waiting: a runtime that has not
     * finished resolving comes back as **initialising** rather than as a
     * timeout, because "ask me again" and "the deadline passed" are different
     * facts and a caller that chose not to wait has not hit any deadline.
     * Everything else it can establish, it establishes — an unapproved
     * provider or a loaded project configuration is reported here exactly as
     * it would be after a full verification.
     *
     * One difference beyond the waiting: a configuration finding is reported
     * on its first observation here, because the confirmation poll verify()
     * makes is a second *wait*, and a caller that asked for a snapshot asked
     * not to wait. A caller deciding whether to run engineering work should
     * call verify(); this is for looking.
     *
     * Nothing may submit engineering work on the strength of this: like every
     * state but "ready", initialising refuses.
     *
     * @param  string|null  $agent  The selected primary agent, or null for every declared agent.
     */
    public function look(
        PreparedWorkspace $prepared,
        RunningServer $running,
        ?string $agent = null,
    ): ServerReadiness {
        $startedAt = hrtime(true);

        try {
            $approved = $this->configuration->approved();

            if ($agent !== null && ! in_array($agent, $approved->agentIdsInMode('primary'), true)) {
                throw OpenCodeException::unknownPrimaryAgent($agent, $approved->agentIdsInMode('primary'));
            }

            $installed = $this->reconcileInstalledConfiguration($approved, $running);

            if ($installed['findings'] !== []) {
                return $this->outcome(
                    $running, ServerReadiness::MISMATCH, EffectiveConfiguration::none(),
                    $installed['checks'], $installed['findings'], 0, $startedAt,
                );
            }

            $observation = $this->observe($prepared, $running, $approved, $agent);
            $checks = [...$installed['checks'], ...$observation['checks']];

            return match (true) {
                $observation['failures'] !== [] => $this->outcome(
                    $running, ServerReadiness::FAILED, $observation['effective'],
                    $checks, $observation['failures'], 1, $startedAt, failure: 'server_identity_mismatch',
                ),
                $observation['enabled'] !== [] => $this->outcome(
                    $running, ServerReadiness::MISMATCH, $observation['effective'],
                    $checks, $observation['enabled'], 1, $startedAt,
                ),
                $observation['pending'] !== [] => $this->outcome(
                    $running, ServerReadiness::INITIALISING, $observation['effective'],
                    $checks, $observation['pending'], 1, $startedAt,
                ),
                $observation['findings'] !== [] => $this->outcome(
                    $running, ServerReadiness::MISMATCH, $observation['effective'],
                    $checks, $observation['findings'], 1, $startedAt,
                ),
                default => $this->outcome(
                    $running, ServerReadiness::READY, $observation['effective'], $checks, [], 1, $startedAt,
                ),
            };
        } catch (OpenCodeException|WorkspaceException $e) {
            return $this->outcome(
                $running, ServerReadiness::FAILED, EffectiveConfiguration::none(),
                [], [$e->getMessage()], 1, $startedAt, failure: $e->type,
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The installed configuration
    |--------------------------------------------------------------------------
    */

    /**
     * Establish that the configuration this server resolved is the approved
     * one.
     *
     * Compared against the digest the launch recorded, and **deliberately not
     * by re-reading the file in the container now**. Two reasons, and the
     * first was found by running this against a real container.
     *
     * Reading it again is not available. Configuration inspection verifies the
     * installed runtime, and runtime verification requires positive
     * confirmation that *no* OpenCode process is running — that is how a stray
     * daemon is caught, and it is not negotiable. Readiness runs while this
     * workspace's own server is running, so asking it that question would
     * describe the Factory's own server as somebody else's stray daemon and
     * fail every readiness check there has ever been.
     *
     * Reading it again would also answer a different question. The digest on
     * the ownership record was taken from the file in the container, under the
     * workspace lock, immediately before this process was launched — so it
     * describes **the bytes this server actually read at startup**. A file
     * replaced since then has not changed what the running runtime resolved,
     * and comparing against the newer bytes would report a mismatch about a
     * configuration no running process has ever seen.
     *
     * What this does catch is the administrator changing the approved baseline
     * underneath a running server: what it resolved can then no longer be
     * established as the Factory's current intent, whatever it resolved, and
     * that is reported before the runtime is asked anything at all.
     *
     * @return array{checks: array<int, string>, findings: array<int, string>}
     */
    private function reconcileInstalledConfiguration(
        NativeConfiguration $approved,
        RunningServer $running,
    ): array {
        $launched = (string) $running->ownership->configurationDigest;

        if (! hash_equals($approved->installedDigest(), $launched)) {
            return ['checks' => [], 'findings' => [
                'the configuration installed in the container is not the approved one, so what the server resolved '
                    .'cannot be established as the Factory\'s intent',
            ]];
        }

        return ['findings' => [], 'checks' => [
            sprintf(
                'the configuration this server was launched against — verified in the container at [%s] under the '
                    .'workspace lock immediately before the launch — is the approved document',
                $this->configuration->systemPath(),
            ),
        ]];
    }

    /*
    |--------------------------------------------------------------------------
    | One observation
    |--------------------------------------------------------------------------
    */

    /**
     * Ask the runtime once, and classify every answer.
     *
     * Two stages, in the order the study measured them happening. The first
     * establishes identity and whether initialisation has finished at all; the
     * second — reached only when it has — compares what resolved against what
     * was installed. Skipping the second while the first is still pending is
     * not an optimisation: a model list read mid-initialisation is an absence
     * that means nothing, and treating it as evidence is how a readiness check
     * rejects a healthy server.
     *
     * @return array{
     *     effective: EffectiveConfiguration,
     *     checks: array<int, string>,
     *     pending: array<int, string>,
     *     findings: array<int, string>,
     *     enabled: array<int, string>,
     *     failures: array<int, string>,
     * }
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function observe(
        PreparedWorkspace $prepared,
        RunningServer $running,
        NativeConfiguration $approved,
        ?string $agent,
    ): array {
        $effective = EffectiveConfiguration::none();
        $checks = $pending = $findings = $enabled = $failures = [];

        $requiredProviders = $approved->providersReachableFrom($agent);
        $requiredAgents = $agent === null
            ? $approved->agentIds()
            : array_values(array_unique([$agent, ...$approved->agentIdsInMode('subagent')]));

        /*
        | Stage one: is this still the server the Factory launched, and has it
        | finished resolving?
        */

        $info = $this->read($prepared, $running, '/api/info');

        if (! $info['response']->successful) {
            $pending[] = sprintf('its information endpoint answered %s', $info['response']->statusDescription());

            return compact('effective', 'checks', 'pending', 'findings', 'enabled', 'failures');
        }

        $reportedPid = (int) ($info['data']['pid'] ?? 0);
        $reportedVersion = (string) ($info['data']['version'] ?? '');

        if ($reportedPid !== $running->pid() || $reportedVersion !== $running->version) {
            $failures[] = sprintf(
                'the endpoint on port %d reports process %d running OpenCode %s and this invocation launched process '
                    .'%d running OpenCode %s, so it is no longer the server readiness is being established for',
                $running->port(),
                $reportedPid,
                $reportedVersion === '' ? 'of an unreported version' : $reportedVersion,
                $running->pid(),
                $running->version,
            );

            return compact('effective', 'checks', 'pending', 'findings', 'enabled', 'failures');
        }

        $checks[] = sprintf(
            'the endpoint still reports process %d and OpenCode %s, which are the ones this invocation launched',
            $reportedPid,
            $reportedVersion,
        );

        $list = $this->read($prepared, $running, '/api/provider');
        $effective = $effective->with(providers: EffectiveConfiguration::providersIn($list['json']));

        if (! $list['response']->successful) {
            $pending[] = sprintf('its provider list answered %s', $list['response']->statusDescription());
        }

        foreach (array_keys($effective->providers) as $resolved) {
            if (! in_array($resolved, $approved->providerIds(), true)) {
                $enabled[] = sprintf(
                    'provider [%s] is enabled in the running runtime and the approved configuration does not declare '
                        .'it, so either a configuration the Factory did not install was loaded or a mandatory policy '
                        .'is not in force',
                    $resolved,
                );
            }
        }

        foreach ($requiredProviders as $required) {
            $provider = $effective->providers[$required] ?? null;

            if ($provider === null) {
                $pending[] = sprintf('provider [%s] has not resolved', $required);

                continue;
            }

            if (! $provider['enabled']) {
                $pending[] = sprintf('provider [%s] has resolved and reports itself not enabled', $required);
            }
        }

        $default = $this->read($prepared, $running, '/api/model/default');

        if (EffectiveConfiguration::reportsStarting($default['json'])) {
            $pending[] = 'the default model reports that a native service is still starting';
        } elseif (! $default['response']->successful) {
            $pending[] = sprintf('the default model answered %s', $default['response']->statusDescription());
        } else {
            $resolved = EffectiveConfiguration::modelReferenceIn($default['json']);
            $effective = $effective->with(defaultModel: $resolved);

            if ($resolved === null) {
                $pending[] = 'the default model answered without naming a provider and a model';
            }
        }

        $effective = $effective->with(starting: $pending !== []);

        if ($pending !== []) {
            // Initialisation is not over. Nothing below would mean anything
            // yet, and asking would only cost requests.
            return compact('effective', 'checks', 'pending', 'findings', 'enabled', 'failures');
        }

        $checks[] = sprintf(
            'every required provider resolved and the default model answered, so initialisation is complete: %s',
            implode(', ', $requiredProviders),
        );

        /*
        | Stage two: is what resolved what was installed?
        */

        $intendedDefault = self::withoutVariant($approved->defaultModel());

        if ($effective->defaultModel !== $intendedDefault) {
            $findings[] = sprintf(
                'the runtime resolved a default model that is not the configured [%s]',
                $approved->defaultModel(),
            );
        } else {
            $checks[] = sprintf('the resolved default model is the configured [%s]', $approved->defaultModel());
        }

        // Models come from "GET /api/model", which is the only route that
        // reports them: a provider answer carries id, name, activation,
        // package and settings, and no models at all. One request describes
        // every provider's, because each model names its own providerID.
        $models = $this->read($prepared, $running, '/api/model');
        $resolved = EffectiveConfiguration::modelsFrom($models['json']);

        if (! $models['response']->successful) {
            $findings[] = sprintf('its model list answered %s', $models['response']->statusDescription());
        }

        $merged = $effective->providers;

        foreach ($merged as $id => $provider) {
            $merged[$id] = [...$provider, 'models' => $resolved[$id] ?? []];
        }

        $effective = $effective->with(providers: $merged);

        foreach ($requiredProviders as $required) {
            $provider = $effective->providers[$required];
            $intendedEndpoint = $approved->endpointFor($required);

            if ($intendedEndpoint !== null && $provider['endpoint'] === null) {
                $findings[] = sprintf(
                    'provider [%s] resolved without reporting an effective endpoint, and [%s] was configured',
                    $required,
                    $intendedEndpoint,
                );
            } elseif ($intendedEndpoint !== null && $provider['endpoint'] !== $intendedEndpoint) {
                // Deliberately not quoting what it resolved to: the
                // configured value is the administrator's own and safe to
                // print, and an effective endpoint is not something to echo
                // into a terminal from a response that also carries a key.
                $enabled[] = sprintf(
                    'provider [%s] resolved an effective endpoint that is not the configured [%s]',
                    $required,
                    $intendedEndpoint,
                );
            } else {
                $checks[] = sprintf(
                    'provider [%s] resolved at its configured endpoint [%s]',
                    $required,
                    (string) $intendedEndpoint,
                );
            }

            foreach ($approved->modelsFor($required) as $model => $variants) {
                if (! array_key_exists($model, $provider['models'])) {
                    $findings[] = sprintf('provider [%s] did not resolve its configured model [%s]', $required, $model);

                    continue;
                }

                $absent = array_values(array_diff($variants, $provider['models'][$model]));

                if ($absent !== []) {
                    $findings[] = sprintf(
                        'model [%s/%s] did not resolve its configured variant(s) %s',
                        $required,
                        $model,
                        implode(', ', $absent),
                    );
                }
            }
        }

        // There is no native route that reports the resolved *small* model, so
        // the selection is verified the only way it can be: the model it names
        // has to be one the runtime actually resolved.
        [$smallProvider, $smallModel] = array_pad(explode('/', self::withoutVariant($approved->smallModel()), 2), 2, '');

        if (! array_key_exists((string) $smallModel, $effective->providers[$smallProvider]['models'] ?? [])) {
            $findings[] = sprintf(
                'the configured small model [%s], which the runtime uses for its own title generation, is not among '
                    .'the models the runtime resolved',
                $approved->smallModel(),
            );
        } else {
            $checks[] = sprintf('the configured small model [%s] resolved', $approved->smallModel());
        }

        $agents = $this->read($prepared, $running, '/api/agent');
        $effective = $effective->with(agents: EffectiveConfiguration::agentsIn($agents['json']));

        foreach ($requiredAgents as $required) {
            $one = $this->read($prepared, $running, '/api/agent/'.rawurlencode($required));

            if (! $one['response']->successful) {
                // The study established this is how a dropped agent presents:
                // an agent whose permission object carries an action v2.7.0
                // does not accept is removed entirely, silently, and its own
                // route answers AgentNotFoundError.
                $findings[] = sprintf(
                    'agent [%s] is configured and did not resolve: its own route answered %s',
                    $required,
                    $one['response']->statusDescription(),
                );

                continue;
            }

            $resolved = EffectiveConfiguration::agentsIn([$required => $one['data']])[$required] ?? null;

            if ($resolved === null) {
                $findings[] = sprintf('agent [%s] answered its own route without describing itself', $required);

                continue;
            }

            $effective = $effective->with(agents: array_replace($effective->agents, [$required => $resolved]));

            $intendedModel = self::withoutVariant($approved->modelForAgent($required) ?? $approved->defaultModel());

            if ($resolved['model'] !== null && self::withoutVariant($resolved['model']) !== $intendedModel) {
                $findings[] = sprintf(
                    'agent [%s] resolved a model that is not the configured [%s]',
                    $required,
                    $approved->modelForAgent($required) ?? $approved->defaultModel(),
                );
            }
        }

        if ($findings === [] && $enabled === []) {
            $checks[] = sprintf(
                'every configured agent resolved with its configured model: %s',
                implode(', ', $requiredAgents),
            );
        }

        $isolation = $this->isolation($prepared, $running, $approved, array_keys($effective->providers));

        $checks = [...$checks, ...$isolation['checks']];
        $findings = [...$findings, ...$isolation['findings']];
        $enabled = [...$enabled, ...$isolation['enabled']];

        $effective = $effective->with(
            sources: $isolation['sources'],
            mcpServers: $isolation['mcp_servers'],
            integrations: $isolation['integrations'],
            skills: $isolation['skills'],
            commands: $isolation['commands'],
        );

        return compact('effective', 'checks', 'pending', 'findings', 'enabled', 'failures');
    }

    /*
    |--------------------------------------------------------------------------
    | Isolation and mandatory policies
    |--------------------------------------------------------------------------
    */

    /**
     * Whether configuration isolation and the mandatory policies are still in
     * force, as far as the runtime will say.
     *
     * **No native route reports the effective policy list**, so none of this
     * reads the policies back: it observes what the policies are *for*. A
     * provider the policies deny — the built-in `opencode` free tier above all
     * — must not be in the provider list; an MCP server must not be attached;
     * an integration must not be connected. The study established that system
     * policies have exactly these effects and that a repository cannot lift
     * them, so their absence is the evidence that is available, and the
     * chapter says plainly that it is evidence of effect and not of presence.
     *
     * Configuration isolation is observable more directly. `GET /api/config`
     * reports the configuration *sources* the runtime loaded, and a source
     * inside the repository checkout is a project configuration that was
     * loaded, whatever `OPENCODE_DISABLE_PROJECT_CONFIG` was set to.
     *
     * Skills and commands are read, reported, and never judged. Whether
     * project isolation also disables a repository's legitimate skills and
     * commands is a real question with an observed answer — recorded in the
     * chapter — and it is not readiness's business to turn either answer into
     * a failure: instructional content belongs to the repository, and
     * providers, models, endpoints and policies belong to the administrator.
     *
     * @param  array<int, string>  $resolvedProviders  The provider ids the runtime listed.
     * @return array{
     *     checks: array<int, string>,
     *     findings: array<int, string>,
     *     enabled: array<int, string>,
     *     sources: array<int, array{type: string|null, path: string|null}>,
     *     mcp_servers: array<int, string>,
     *     integrations: array<int, string>,
     *     skills: array<int, string>,
     *     commands: array<int, string>,
     * }
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function isolation(
        PreparedWorkspace $prepared,
        RunningServer $running,
        NativeConfiguration $approved,
        array $resolvedProviders,
    ): array {
        $checks = $findings = $enabled = [];

        $config = $this->read($prepared, $running, '/api/config');
        $sources = EffectiveConfiguration::sourcesIn($config['json']);

        $system = $this->configuration->systemPath();
        $checkout = rtrim($prepared->containerWorkspaceFolder, '/');
        $paths = array_values(array_filter(array_map(fn (array $s) => $s['path'], $sources)));

        if (! $config['response']->successful) {
            $findings[] = sprintf('its configuration sources answered %s', $config['response']->statusDescription());
        } elseif (! in_array($system, $paths, true)) {
            $findings[] = sprintf(
                'the runtime does not report the system configuration [%s] among the sources it loaded',
                $system,
            );
        } else {
            $checks[] = sprintf('the runtime loaded the system configuration [%s]', $system);
        }

        foreach ($paths as $path) {
            if ($path === $checkout || str_starts_with($path, $checkout.'/')) {
                $enabled[] = sprintf(
                    'the runtime loaded a configuration source from inside the repository checkout [%s], so project '
                        .'configuration isolation is not in force and the repository can influence providers, models '
                        .'and policies',
                    $path,
                );
            }
        }

        if ($enabled === [] && $findings === []) {
            $checks[] = sprintf(
                'no configuration source inside the repository checkout [%s] was loaded, so project configuration '
                    .'isolation is in force',
                $checkout,
            );
        }

        $mcp = $this->read($prepared, $running, '/api/mcp');
        $servers = EffectiveConfiguration::identifiersIn($mcp['json'], 'servers');

        if ($servers !== []) {
            $enabled[] = sprintf(
                'the runtime has MCP server(s) %s, which the mandatory "mcp.use" deny policy exists to prevent',
                implode(', ', $servers),
            );
        }

        $connected = EffectiveConfiguration::connectedIntegrationsIn(
            $this->read($prepared, $running, '/api/integration')['json']
        );

        if ($connected !== []) {
            $enabled[] = sprintf(
                'the runtime reports integration(s) %s as connected, which the mandatory "integration.connect" deny '
                    .'policy exists to prevent',
                implode(', ', $connected),
            );
        }

        if ($servers === [] && $connected === []) {
            $checks[] = 'no MCP server is attached and no integration is connected, which is what the mandatory '
                .'policies require';
        }

        // The deny-by-default policy's most visible effect. The built-in
        // "opencode" provider is enabled out of the box, points at a third
        // party and ships a working public key, so its absence from a resolved
        // provider list is the strongest positive evidence available that
        // "provider.use * deny" is actually in force. Nothing reads the policy
        // list back, because no native route reports one.
        if (! in_array('opencode', $resolvedProviders, true) && $approved->policies()->denies('provider.use', 'opencode')) {
            $checks[] = 'the built-in "opencode" provider — enabled out of the box, pointed at a third party and '
                .'carrying a working public key — is not among the resolved providers, so the mandatory '
                .'"provider.use" deny is in force';
        }

        $skills = EffectiveConfiguration::identifiersIn($this->read($prepared, $running, '/api/skill')['json'], 'skills');
        $commands = EffectiveConfiguration::identifiersIn($this->read($prepared, $running, '/api/command')['json'], 'commands');

        $checks[] = sprintf(
            'the runtime loaded %d skill(s) and %d command(s), which are reported and not judged',
            count($skills),
            count($commands),
        );

        return [
            'checks' => $checks,
            'findings' => $findings,
            'enabled' => $enabled,
            'sources' => $sources,
            'mcp_servers' => $servers,
            'integrations' => $connected,
            'skills' => $skills,
            'commands' => $commands,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Plumbing
    |--------------------------------------------------------------------------
    */

    /**
     * One authenticated read.
     *
     * Always a GET, always an API route that reads, and the body is decoded
     * here and nowhere stored. The transport reports no status code for a
     * successful response — the native client prints none — so success is read
     * from `successful` and a code is only ever used when there is one.
     *
     * @return array{response: OpenCodeResponse, json: array<mixed>, data: array<mixed>}
     *
     * @throws OpenCodeException
     * @throws WorkspaceException
     */
    private function read(PreparedWorkspace $prepared, RunningServer $running, string $path): array
    {
        $response = $this->transport->request(
            $prepared,
            $running->connection,
            'GET',
            $path,
            timeout: $this->requestTimeout(),
        );

        $body = $response->json() ?? [];

        return ['response' => $response, 'json' => $body, 'data' => EffectiveConfiguration::payload($body)];
    }

    /** One model reference without its variant suffix. */
    private static function withoutVariant(string $reference): string
    {
        return explode('#', $reference, 2)[0];
    }

    /**
     * @param  array<int, string>  $checks
     * @param  array<int, string>  $findings
     */
    private function outcome(
        RunningServer $running,
        string $state,
        EffectiveConfiguration $effective,
        array $checks,
        array $findings,
        int $attempts,
        int $startedAt,
        ?string $failure = null,
    ): ServerReadiness {
        return new ServerReadiness(
            workspaceId: $running->workspaceId(),
            state: $state,
            effective: $effective,
            checks: $checks,
            findings: $findings,
            attempts: $attempts,
            elapsedMs: (int) round((hrtime(true) - $startedAt) / 1_000_000),
            failure: $failure,
        );
    }

    private function elapsedSeconds(int $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000_000);
    }

    private function timeout(): int
    {
        return max(1, (int) config('factory.opencode.readiness.timeout'));
    }

    private function requestTimeout(): int
    {
        return max(1, (int) config('factory.opencode.readiness.request_timeout'));
    }
}
