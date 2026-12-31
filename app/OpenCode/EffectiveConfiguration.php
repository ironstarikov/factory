<?php

namespace App\OpenCode;

/**
 * What one running OpenCode server has actually resolved, as far as the
 * Factory needs to know it.
 *
 * ## Native OpenCode is the authority, and this is deliberately narrow
 *
 * The Factory does not re-implement OpenCode's configuration resolution. It
 * asks the running runtime what it resolved and compares the answer against
 * the configuration it installed. So this is not a second configuration model:
 * it is an *extract*, and only of the fields a readiness decision turns on —
 * provider identifiers and their effective endpoints, the models and variants
 * those providers resolved, agent identifiers with their mode and model, the
 * resolved default model, which configuration sources the runtime loaded, and
 * whether anything outside the approved set is enabled.
 *
 * Nothing else is read. There is no field here for a price, a header, a
 * package name, a tool list or a prompt, because readiness does not ask about
 * any of those, and a value object that carried them would be a second
 * implementation of OpenCode's own document with a different name.
 *
 * ## Why extraction, and not the body
 *
 * **The native configuration routes resolve credentials into their
 * responses.** The feasibility study found the provider API key in
 * `GET /api/provider` and in `GET /api/model/default`. A readiness check that
 * carried a response body around — in a value object, a log line, an
 * exception, a cache entry, or even as a digest — would be publishing an
 * engineering credential as a side effect of asking whether the runtime had
 * started.
 *
 * So extraction happens at the boundary: every static reader below pulls
 * *named* fields out of a decoded body and the body is dropped. Provider
 * settings are the sharp case — `settings` carries `apiKey` next to
 * `baseURL`, so `baseURL` is read by name and the rest of the object is never
 * copied anywhere. Nothing in this class holds a secret, and nothing in it
 * holds a hash of one either: there is no fingerprint of a response here, on
 * purpose, because a digest of a secret-bearing body is still derived from the
 * secret.
 *
 * ## Shapes
 *
 * The native shapes are read defensively, because they are not uniform.
 * Measured against the real 2.7.0 runtime: nearly every route answers an
 * envelope, `{"location":{"directory":…},"data":…}`, and `GET /api/config`
 * answers a bare list with no envelope at all; a provider answer carries no
 * models and reports enablement as `"activation":"enabled"` rather than as a
 * boolean; a command carries a `name` and no `id`; and `data` is null while
 * the runtime is still resolving. Each reader therefore unwraps tolerantly,
 * accepts the shapes that were observed, and reports nothing rather than
 * guessing when it is handed something else. An absent field is an absence; it
 * is never defaulted into a value that would make a check pass.
 */
final readonly class EffectiveConfiguration
{
    public function __construct(
        /**
         * Resolved providers, as id => facts.
         *
         * @var array<string, array{endpoint: string|null, enabled: bool, models: array<string, array<int, string>>}>
         */
        public array $providers,
        /**
         * Resolved agents, as id => facts.
         *
         * @var array<string, array{mode: string|null, model: string|null}>
         */
        public array $agents,
        /** The resolved default model as "provider/model", or null when it has not resolved. */
        public ?string $defaultModel,
        /** Whether the runtime answered that a service is still starting. */
        public bool $starting,
        /**
         * The configuration sources the runtime loaded, as type => path pairs.
         *
         * @var array<int, array{type: string|null, path: string|null}>
         */
        public array $sources,
        /** MCP server identifiers the runtime has. @var array<int, string> */
        public array $mcpServers,
        /** Integration identifiers the runtime reports as connected or enabled. @var array<int, string> */
        public array $integrations,
        /** Skill identifiers the runtime loaded. @var array<int, string> */
        public array $skills,
        /** Command identifiers the runtime loaded. @var array<int, string> */
        public array $commands,
    ) {}

    /** Nothing resolved yet, which is what a server that has just started has. */
    public static function none(): self
    {
        return new self([], [], null, false, [], [], [], [], []);
    }

    /** The same extract with one set of fields replaced. */
    public function with(
        ?array $providers = null,
        ?array $agents = null,
        ?string $defaultModel = null,
        ?bool $starting = null,
        ?array $sources = null,
        ?array $mcpServers = null,
        ?array $integrations = null,
        ?array $skills = null,
        ?array $commands = null,
    ): self {
        return new self(
            providers: $providers ?? $this->providers,
            agents: $agents ?? $this->agents,
            defaultModel: $defaultModel ?? $this->defaultModel,
            starting: $starting ?? $this->starting,
            sources: $sources ?? $this->sources,
            mcpServers: $mcpServers ?? $this->mcpServers,
            integrations: $integrations ?? $this->integrations,
            skills: $skills ?? $this->skills,
            commands: $commands ?? $this->commands,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Reading native answers
    |--------------------------------------------------------------------------
    */

    /**
     * Providers, from `GET /api/provider` or one `GET /api/provider/{id}`.
     *
     * `settings.baseURL` is read by name and `settings` itself is never
     * copied: measured against the real 2.7.0 runtime, the resolved `apiKey`
     * sits beside it in both of those answers.
     *
     * Enablement is read from `activation`, which is what the runtime actually
     * reports — `"activation": "enabled"` — with the documented `enabled`
     * boolean accepted as a fallback. Neither being present is read as
     * enabled: a provider the runtime lists without qualification is a
     * provider it has.
     *
     * **A provider answer carries no models.** The real routes report
     * `id`, `integrationID`, `name`, `activation`, `package` and `settings`
     * and nothing else, so models are read from `GET /api/model` instead and
     * merged in by modelsFrom(). A reader that expected them here would have
     * concluded that a perfectly resolved provider had resolved no models at
     * all, which is exactly what the first version of this did.
     *
     * @param  array<mixed>  $body
     * @return array<string, array{endpoint: string|null, enabled: bool, models: array<string, array<int, string>>}>
     */
    public static function providersIn(array $body): array
    {
        $providers = [];

        foreach (self::entries(self::payload($body), 'providers') as $id => $provider) {
            $id = self::identify($provider, $id);

            if ($id === null || ! is_array($provider)) {
                continue;
            }

            $settings = $provider['settings'] ?? null;
            $endpoint = is_array($settings) ? ($settings['baseURL'] ?? null) : null;
            $activation = $provider['activation'] ?? null;

            $providers[$id] = [
                'endpoint' => is_string($endpoint) ? $endpoint : null,
                'enabled' => is_string($activation)
                    ? $activation === 'enabled'
                    : ($provider['enabled'] ?? true) !== false,
                'models' => [],
            ];
        }

        return $providers;
    }

    /**
     * Resolved models, from `GET /api/model`, as provider id => model id =>
     * variant ids.
     *
     * The only route that reports them. Each entry names its own `providerID`
     * and `modelID`, so one request describes every provider's models; a model
     * the runtime reports as not enabled or not active is left out, because an
     * unavailable model is not an available one.
     *
     * @param  array<mixed>  $body
     * @return array<string, array<string, array<int, string>>>
     */
    public static function modelsFrom(array $body): array
    {
        $models = [];

        foreach (self::entries(self::payload($body), 'models') as $key => $model) {
            if (! is_array($model)) {
                continue;
            }

            $provider = $model['providerID'] ?? null;
            $id = self::identify($model, $key);

            if (! is_string($provider) || $provider === '' || $id === null) {
                continue;
            }

            if (($model['enabled'] ?? true) === false || ($model['status'] ?? 'active') !== 'active') {
                continue;
            }

            $models[$provider][$id] = self::variantsIn($model);
        }

        return $models;
    }

    /**
     * One model's variant identifiers.
     *
     * @param  array<mixed>  $model
     * @return array<int, string>
     */
    private static function variantsIn(array $model): array
    {
        $variants = [];

        foreach (is_array($model['variants'] ?? null) ? $model['variants'] : [] as $variant) {
            $name = is_array($variant) ? ($variant['id'] ?? null) : $variant;

            if (is_string($name) && $name !== '') {
                $variants[] = $name;
            }
        }

        return $variants;
    }

    /**
     * Agents, from `GET /api/agent` or one `GET /api/agent/{id}`.
     *
     * A model reference is rebuilt from `providerID` and the model id when the
     * runtime reports them separately, which is the shape `Model.Ref` uses.
     *
     * @param  array<mixed>  $body
     * @return array<string, array{mode: string|null, model: string|null}>
     */
    public static function agentsIn(array $body): array
    {
        $agents = [];

        foreach (self::entries(self::payload($body), 'agents') as $id => $agent) {
            $id = self::identify($agent, $id);

            if ($id === null || ! is_array($agent)) {
                continue;
            }

            $mode = $agent['mode'] ?? null;

            $agents[$id] = [
                'mode' => is_string($mode) ? $mode : null,
                'model' => self::modelReferenceIn(is_array($agent['model'] ?? null) ? $agent['model'] : $agent),
            ];
        }

        return $agents;
    }

    /**
     * One resolved model reference as "provider/model", or null.
     *
     * `GET /api/model/default` answers a model object; an agent may carry
     * either a reference string or the same object. Both are read, and nothing
     * else about the model is.
     *
     * @param  array<mixed>  $body
     */
    public static function modelReferenceIn(array $body): ?string
    {
        $body = self::payload($body);

        if (is_string($body['model'] ?? null)) {
            return $body['model'];
        }

        $provider = $body['providerID'] ?? null;
        $model = $body['modelID'] ?? $body['id'] ?? null;

        if (! is_string($provider) || ! is_string($model) || $provider === '' || $model === '') {
            return null;
        }

        return $provider.'/'.$model;
    }

    /**
     * Whether one answer says a native service has not finished starting.
     *
     * Measured: `GET /api/model/default` answered `{"code":"service_starting"}`
     * at t=995 ms while `GET /api/info` had been answering since t=44 ms. It is
     * the runtime's own word for "ask again", and the one signal that
     * distinguishes a slow start from a broken configuration.
     *
     * @param  array<mixed>  $body
     */
    public static function reportsStarting(array $body): bool
    {
        $payload = self::payload($body);

        foreach ([$body['code'] ?? null, $body['error']['code'] ?? null, $payload['code'] ?? null] as $code) {
            if (is_string($code) && str_contains($code, 'starting')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The configuration sources the runtime loaded, from `GET /api/config`.
     *
     * The route reports *sources* and not an effective document — the study
     * established that, and the real runtime confirms it: a list of entries
     * carrying `type`, `path` and an `info` object holding that document's own
     * contents. Only `type` and `path` are read, and `info` is deliberately
     * not descended into: it is a whole configuration document, and reading
     * paths out of it would invent sources the runtime never loaded.
     *
     * Sources are what configuration isolation is visible in. A path inside
     * the repository checkout is a project configuration that was loaded,
     * whatever `OPENCODE_DISABLE_PROJECT_CONFIG` was set to.
     *
     * @param  array<mixed>  $body
     * @return array<int, array{type: string|null, path: string|null}>
     */
    public static function sourcesIn(array $body): array
    {
        $sources = [];

        foreach (self::entries(self::payload($body), 'sources') as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null)) {
                continue;
            }

            $type = $entry['type'] ?? null;

            $sources[] = ['type' => is_string($type) ? $type : null, 'path' => $entry['path']];
        }

        return $sources;
    }

    /**
     * The identifiers one listing route reports.
     *
     * Used for skills, commands and MCP servers, where readiness needs to know
     * *which* are there and nothing else about them.
     *
     * @param  array<mixed>  $body
     * @return array<int, string>
     */
    public static function identifiersIn(array $body, string ...$wrappers): array
    {
        $identifiers = [];

        foreach (self::entries(self::payload($body), ...$wrappers) as $key => $entry) {
            $id = self::identify($entry, $key);

            if ($id !== null) {
                $identifiers[] = $id;
            }
        }

        return array_values(array_unique($identifiers));
    }

    /**
     * The integrations one `GET /api/integration` answer reports as live.
     *
     * A listing of integrations the runtime *knows about* is not a set of
     * integrations that are enabled, so an entry counts only when it says so
     * itself — `connected` or `enabled` true. An entry that says neither is
     * reported as not live, and the chapter records that this distinction
     * rests on fields whose presence is not guaranteed.
     *
     * @param  array<mixed>  $body
     * @return array<int, string>
     */
    public static function connectedIntegrationsIn(array $body): array
    {
        $connected = [];

        foreach (self::entries(self::payload($body), 'integrations') as $key => $entry) {
            $id = self::identify($entry, $key);

            if ($id === null || ! is_array($entry)) {
                continue;
            }

            if (($entry['connected'] ?? false) === true || ($entry['enabled'] ?? false) === true) {
                $connected[] = $id;
            }
        }

        return array_values(array_unique($connected));
    }

    /*
    |--------------------------------------------------------------------------
    | Shapes
    |--------------------------------------------------------------------------
    */

    /**
     * What one native answer actually carries.
     *
     * Nearly every v2.7.0 route answers an envelope —
     * `{"location":{"directory":…},"data":…}` — and the interesting part is
     * `data`. A `data` of null is the runtime's way of saying "not resolved
     * yet", and it unwraps to nothing rather than to the envelope, so a reader
     * can never mistake the envelope's own keys for content. `GET /api/config`
     * answers a bare list with no envelope at all, which is why this is a
     * tolerant unwrap and not an assumption.
     *
     * @param  array<mixed>  $body
     * @return array<mixed>
     */
    public static function payload(array $body): array
    {
        if (! array_key_exists('data', $body)) {
            return $body;
        }

        return is_array($body['data']) ? $body['data'] : [];
    }

    /**
     * The entries of one native listing, whichever of the observed shapes it
     * arrived in.
     *
     * A bare list, a map keyed by identifier, or either of those inside a
     * `data` or a named wrapper. Anything else yields nothing, because a
     * reader that guesses at an unrecognised shape is a reader that can
     * silently decide a provider resolved.
     *
     * @param  array<mixed>  $body
     * @return array<array-key, mixed>
     */
    private static function entries(array $body, string ...$wrappers): array
    {
        foreach ([...$wrappers, 'data'] as $wrapper) {
            if (is_array($body[$wrapper] ?? null)) {
                return $body[$wrapper];
            }
        }

        return $body;
    }

    /**
     * One entry's identifier: its own `id`, or the key it was listed under.
     *
     * @param  array-key  $key
     */
    private static function identify(mixed $entry, mixed $key): ?string
    {
        if (is_array($entry) && is_string($entry['id'] ?? null) && $entry['id'] !== '') {
            return $entry['id'];
        }

        // Commands are identified by "name" and carry no "id" at all,
        // measured against the real runtime.
        if (is_array($entry) && is_string($entry['name'] ?? null) && $entry['name'] !== '') {
            return $entry['name'];
        }

        if (is_string($key) && $key !== '') {
            return $key;
        }

        return is_string($entry) && $entry !== '' ? $entry : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    */

    /**
     * What an operator may be shown.
     *
     * Safe in full, by construction rather than by filtering: every field was
     * extracted by name and no response body, body fragment or body digest
     * ever reached this object.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $providers = [];

        foreach ($this->providers as $id => $provider) {
            $providers[$id] = [
                'endpoint' => $provider['endpoint'],
                'enabled' => $provider['enabled'],
                'models' => array_keys($provider['models']),
            ];
        }

        return [
            'providers' => $providers,
            'agents' => $this->agents,
            'default_model' => $this->defaultModel,
            'starting' => $this->starting,
            'sources' => array_map(fn (array $s) => $s['path'], $this->sources),
            'mcp_servers' => $this->mcpServers,
            'integrations' => $this->integrations,
            'skills' => $this->skills,
            'commands' => $this->commands,
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
