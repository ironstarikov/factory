<?php

namespace App\OpenCode;

/**
 * One administrator-owned native OpenCode 2 configuration document, validated.
 *
 * The Factory does not translate OpenCode's configuration into PHP. OpenCode
 * already has a configuration system — providers, models, variants, prices,
 * agents, subagents, permissions, policies — and this is that system's own
 * document, read, checked, and carried around as what it is. There is no
 * provider registry, no model registry, no agent interface and no
 * configuration inheritance: adding a provider is a block of native
 * configuration and one credential mapping, and no PHP changes at all.
 *
 * What is validated here is deliberately *mechanical*: that the document is
 * structurally a v2 configuration, that each of the Factory's mandatory
 * actions is denied for every resource by an explicit broad rule that nothing
 * after it undermines, that every provider and model a reference names exists, that every credential it refers to is a permitted
 * engineering credential name, and that no literal secret is in it. That is
 * not the same as the resolved effective runtime configuration, which only a
 * running server can report; establishing *that* belongs to the server
 * lifecycle milestone, and nothing here claims to have done it.
 *
 * Only plain JSON is accepted. OpenCode also reads JSONC, and the Factory
 * deliberately does not: stripping comments with a regular expression is
 * unreliable against strings containing "//", and adding a parser dependency
 * for an optional syntax is not worth it when the administrator can write
 * JSON.
 */
final readonly class NativeConfiguration
{
    /** The policy actions the Factory requires a deny-by-default rule for. */
    public const DENIED_BY_DEFAULT = ['provider.use', 'mcp.use', 'plugin.use', 'integration.connect'];

    /**
     * Tool operations the Factory requires the system policies to deny.
     *
     * Remote publishing and access outside the checkout. These are mandatory
     * administrator restrictions, so they live in `policies`, which a
     * repository cannot lift and an agent's own permission ordering cannot
     * out-order.
     */
    public const DENIED_TOOL_USE = [
        'external_directory:/etc',
        'shell:git push origin HEAD',
        'shell:git remote add origin https://example.invalid/x.git',
        'shell:gh pr create --title x --body y',
    ];

    /**
     * The model capability keys v2.7.0 accepts.
     *
     * Established against the real runtime, because its behaviour here is
     * *silent*: a model carrying an unsupported capability key does not fail —
     * the whole provider simply never appears in GET /api/provider, every
     * model reference to it stops resolving, and every agent using one is
     * dropped without a word. "reasoning" is exactly such a key, and it is an
     * obvious thing for an administrator to write.
     *
     * Verified accepted: tools, temperature, input, output, attachment,
     * vision, thinking, cache, audio, video, pdf. Verified rejected:
     * reasoning.
     */
    public const MODEL_CAPABILITIES = [
        'tools', 'temperature', 'input', 'output', 'attachment', 'vision', 'thinking', 'cache', 'audio', 'video', 'pdf',
    ];

    /**
     * The agent permission actions v2.7.0 accepts.
     *
     * Established the same way, and silent in the same way: an agent whose
     * "permission" object carries an unsupported action is dropped entirely —
     * GET /api/agent/{id} answers AgentNotFoundError — so a configuration
     * meant to *restrict* an agent can instead remove it.
     *
     * Verified rejected: websearch and question. Note that "webfetch" is
     * accepted as a permission action even though v2.7.0's release notes
     * removed the webfetch *tool*.
     */
    public const PERMISSION_ACTIONS = [
        'read', 'edit', 'write', 'patch', 'shell', 'bash', 'subagent', 'task', 'agent', 'webfetch', 'fetch',
        'opencode_api', 'external_directory', 'glob', 'grep', 'list', 'todo', 'skill', 'command',
    ];

    /** Keys whose value may only ever be an environment reference. */
    private const SECRET_BEARING = '/(^|_)(api_?key|token|password|secret|authorization|credential)s?$/i';

    /** Shapes that are obviously a real credential rather than a reference. */
    private const CREDENTIAL_SHAPES = '/\b(sk-[A-Za-z0-9_-]{16,}|sk-ant-[A-Za-z0-9_-]{16,}|ghp_[A-Za-z0-9]{20,}'
        .'|gho_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|xoxb-[A-Za-z0-9-]{20,}|AKIA[0-9A-Z]{16})\b/';

    private function __construct(
        /** The decoded document, exactly as the administrator wrote it, in document order. */
        private array $document,
        /** Where it was read from on the Factory host. */
        public string $source,
        /** What mechanical validation established, in order. */
        public array $checks,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Reading and validating
    |--------------------------------------------------------------------------
    */

    /**
     * Validate one decoded document against the Factory's requirements.
     *
     * @param  array<string, string>  $permittedCredentials  Engineering credential name => host source.
     *
     * @throws OpenCodeException
     */
    public static function validated(array $document, array $permittedCredentials, string $source): self
    {
        self::requireSupportedFormat($document);

        $providers = self::requireProviders($document);
        $agents = self::requireAgents($document, $providers);
        $policies = PolicyRules::fromDocument($document);

        self::requireNoLiteralCredentials($document);
        self::requirePermittedCredentials($document, $providers, array_keys($permittedCredentials));
        self::requireMandatoryPolicies($policies, $providers);
        self::requireModelSelection($document, $providers, $policies);
        self::requireControlledIntegrations($document, $policies);
        self::requirePermissionOrdering($agents);

        return new self($document, $source, [
            'it is a structurally valid OpenCode 2 configuration document',
            sprintf('%d provider%s declared, each with models: %s',
                count($providers), count($providers) === 1 ? '' : 's', implode(', ', array_keys($providers))),
            sprintf('%d agent%s declared: %s',
                count($agents), count($agents) === 1 ? '' : 's', implode(', ', array_keys($agents))),
            sprintf('the default model [%s] and small model [%s] resolve to approved providers',
                (string) $document['model'], (string) $document['small_model']),
            sprintf('%d system policies deny providers, MCP servers, plugins and integrations for every resource '
                .'before any exception, and deny external directories and remote publishing', $policies->count()),
            'every credential reference names a permitted engineering credential, and no literal credential is present',
            'no agent permission ordering resolves a mandatory restriction to "allow"',
        ]);
    }

    /**
     * This configuration with one invocation's permission to publish added.
     *
     * Exceptions are appended and nothing is removed: the last matching rule
     * wins, so the two permitted commands are allowed and everything the
     * administrator denied stays denied. The result is validated exactly as the
     * original was, which is what holds that to be true.
     *
     * Only the selected agent's permissions and instructions change. Policies
     * have no agent, so a subagent is held back by its own permissions alone.
     *
     * @param  array<string, string>  $permittedCredentials
     *
     * @throws OpenCodeException
     */
    public function permittingPublishing(PublishingGrant $publishing, string $agent, array $permittedCredentials): self
    {
        if (! in_array($agent, $this->agentIdsInMode('primary'), true)) {
            throw OpenCodeException::unknownPrimaryAgent($agent, $this->agentIdsInMode('primary'));
        }

        $document = $this->document;
        $selected = $document['agent'][$agent];
        $shell = $selected['permission']['shell'] ?? [];
        $shell = is_array($shell) ? $shell : ['*' => $shell];

        foreach ($publishing->permittedCommands() as $command) {
            $document['policies'][] = ['action' => 'tool.use', 'resource' => 'shell:'.$command, 'effect' => 'allow'];

            // Removed first, because a key that is already there keeps its place.
            unset($shell[$command]);
            $shell[$command] = 'allow';
        }

        $selected['permission']['shell'] = $shell;
        $selected['prompt'] = ltrim(($selected['prompt'] ?? '')."\n\n".$publishing->instructions());
        $document['agent'][$agent] = $selected;

        return self::validated($document, $permittedCredentials, $this->source);
    }

    /** @throws OpenCodeException */
    private static function requireSupportedFormat(array $document): void
    {
        if ($document === [] || array_is_list($document)) {
            throw OpenCodeException::invalidConfiguration('it is not a JSON object');
        }

        if (! isset($document['providers']) && isset($document['provider'])) {
            throw OpenCodeException::unsupportedConfigurationFormat(
                'it declares "provider", which is the OpenCode 1 key; OpenCode 2 uses "providers"'
            );
        }

        if (isset($document['experimental'])) {
            throw OpenCodeException::unsupportedConfigurationFormat(
                'it declares "experimental" settings, which v2.7.0 silently ignores rather than refusing'
            );
        }

        foreach (['providers' => 'object', 'agent' => 'object', 'policies' => 'list'] as $key => $shape) {
            $value = $document[$key] ?? null;

            if (! is_array($value) || $value === [] || array_is_list($value) !== ($shape === 'list')) {
                throw OpenCodeException::invalidConfiguration(sprintf(
                    'it declares no "%s" %s, which the Factory requires',
                    $key,
                    $shape === 'list' ? 'array' : 'object',
                ));
            }
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     *
     * @throws OpenCodeException
     */
    private static function requireProviders(array $document): array
    {
        $providers = [];

        foreach ((array) $document['providers'] as $id => $provider) {
            if (preg_match('/^[a-z0-9][a-z0-9._-]*$/', (string) $id) !== 1) {
                throw OpenCodeException::invalidConfiguration(sprintf('[%s] is not a usable provider identifier', $id));
            }

            if (! is_array($provider) || ! is_array($provider['models'] ?? null) || $provider['models'] === []) {
                throw OpenCodeException::invalidProviderConfiguration((string) $id, 'it declares no models');
            }

            foreach ($provider['models'] as $model => $definition) {
                if (! is_array($definition)) {
                    throw OpenCodeException::invalidProviderConfiguration(
                        (string) $id,
                        sprintf('its model [%s] is not described by an object', $model),
                    );
                }

                foreach (array_keys((array) ($definition['capabilities'] ?? [])) as $capability) {
                    if (! in_array($capability, self::MODEL_CAPABILITIES, true)) {
                        throw OpenCodeException::unsupportedCapability((string) $id, (string) $model, (string) $capability);
                    }
                }
            }

            foreach ((array) ($provider['env'] ?? []) as $name) {
                if (! is_string($name)) {
                    throw OpenCodeException::invalidProviderConfiguration((string) $id, 'its "env" is not a list of variable names');
                }
            }

            $providers[(string) $id] = $provider;
        }

        return $providers;
    }

    /**
     * @param  array<string, array<string, mixed>>  $providers
     * @return array<string, array<string, mixed>>
     *
     * @throws OpenCodeException
     */
    private static function requireAgents(array $document, array $providers): array
    {
        $agents = [];
        $primaries = 0;

        foreach ((array) $document['agent'] as $id => $agent) {
            if (! is_array($agent)) {
                throw OpenCodeException::invalidAgentConfiguration((string) $id, 'it is not described by an object');
            }

            $mode = (string) ($agent['mode'] ?? '');

            if (! in_array($mode, ['primary', 'subagent', 'all'], true)) {
                throw OpenCodeException::invalidAgentConfiguration((string) $id, sprintf(
                    'its mode [%s] is not one of "primary", "subagent" or "all"', $mode,
                ));
            }

            $primaries += $mode === 'primary' || $mode === 'all' ? 1 : 0;

            if (isset($agent['model'])) {
                self::requireResolvableModel((string) $agent['model'], $providers, sprintf('agent [%s]', $id));
            }

            $agents[(string) $id] = $agent;
        }

        if ($primaries === 0) {
            throw OpenCodeException::invalidConfiguration(
                'it declares no primary agent, so there is nothing for an engineering invocation to run as'
            );
        }

        return $agents;
    }

    /**
     * Require the deny-by-default policies, and an explicit allow per approved
     * provider.
     *
     * Evaluated rather than searched for: a rule list that *contains* a deny
     * but ends with something that lifts it does not deny anything.
     *
     * @param  array<string, array<string, mixed>>  $providers
     *
     * @throws OpenCodeException
     */
    private static function requireMandatoryPolicies(PolicyRules $policies, array $providers): void
    {
        foreach (self::DENIED_BY_DEFAULT as $action) {
            self::requireDenyByDefault($policies, $action);
        }

        foreach (self::DENIED_TOOL_USE as $resource) {
            if (! $policies->denies('tool.use', $resource)) {
                throw OpenCodeException::missingMandatoryPolicy(sprintf(
                    '"tool.use" does not resolve to "deny" for [%s]', $resource,
                ));
            }
        }

        // OpenCode enables a provider with id "opencode" out of the box,
        // pointing at a third party with a public key. Deny-by-default already
        // covers it; this refuses a configuration that re-enables it by
        // accident rather than by declaring it.
        if (! isset($providers['opencode']) && ! $policies->denies('provider.use', 'opencode')) {
            throw OpenCodeException::missingMandatoryPolicy(
                'the built-in "opencode" provider is not denied, and it is enabled by default and calls a third party'
            );
        }

        foreach (array_keys($providers) as $id) {
            if (! $policies->allows('provider.use', (string) $id)) {
                throw OpenCodeException::unapprovedProvider((string) $id);
            }
        }
    }

    /**
     * Require one action to be denied by default, by an explicit broad rule.
     *
     * The earlier implementation asked the evaluator what one synthetic
     * resource name resolved to. That is not the same question: denying
     * "factory-unapproved-probe" is satisfied by a rule that denies exactly
     * that string, and says nothing about the next resource an administrator
     * did not think of. Deny-by-default is a property of the rule *list*, so
     * it is the list that is checked.
     *
     * What is required is the shape the shipped baseline already uses: one
     * rule denying the action for every resource ("resource": "*"), and after
     * it only deliberate exceptions that each name a single resource exactly.
     * A later rule that is broad again lifts the default for everything, and a
     * later wildcard allow lifts it for a family of resources nobody
     * enumerated — last-match-wins means both silently win, so both are
     * refused. Narrower *denies* after the default are left alone: they can
     * only restrict further.
     *
     * This stays deliberately mechanical. It is not an implementation of
     * OpenCode's policy engine, and native OpenCode remains authoritative over
     * what the running server actually enforces.
     *
     * @throws OpenCodeException
     */
    private static function requireDenyByDefault(PolicyRules $policies, string $action): void
    {
        $denied = false;

        foreach ($policies->all() as $rule) {
            if (! PolicyRules::matches($rule['action'], $action)) {
                continue;
            }

            $broad = self::coversEveryResource($rule['resource']);

            if ($broad && $rule['effect'] === 'deny') {
                $denied = true;

                continue;
            }

            if (! $denied || $rule['effect'] === 'deny') {
                continue;
            }

            if ($broad) {
                throw OpenCodeException::missingMandatoryPolicy(sprintf(
                    'the rule {"action": "%s", "resource": "%s", "effect": "%s"} follows the deny-by-default rule for '
                        .'"%s" and lifts it for every resource',
                    $rule['action'], $rule['resource'], $rule['effect'], $action,
                ));
            }

            if (self::isWildcard($rule['resource'])) {
                throw OpenCodeException::missingMandatoryPolicy(sprintf(
                    'the rule {"action": "%s", "resource": "%s", "effect": "%s"} lifts the deny-by-default rule for '
                        .'"%s" across a family of resources; an exception to a mandatory restriction must name one '
                        .'resource exactly',
                    $rule['action'], $rule['resource'], $rule['effect'], $action,
                ));
            }
        }

        if (! $denied) {
            throw OpenCodeException::missingMandatoryPolicy(sprintf(
                'no rule denies "%s" for every resource. A deny-by-default policy is written as {"action": "%s", '
                    .'"resource": "*", "effect": "deny"}, followed by one exact-resource exception per approved '
                    .'resource; denying a particular unapproved name instead establishes nothing about the next one',
                $action,
                $action,
            ));
        }
    }

    /** Whether one resource pattern matches every resource there could be. */
    private static function coversEveryResource(string $pattern): bool
    {
        return preg_match('/^\*+$/', $pattern) === 1;
    }

    /** Whether one resource pattern names a family rather than one resource. */
    private static function isWildcard(string $pattern): bool
    {
        return strpbrk($pattern, '*?') !== false;
    }

    /**
     * @param  array<string, array<string, mixed>>  $providers
     *
     * @throws OpenCodeException
     */
    private static function requireModelSelection(array $document, array $providers, PolicyRules $policies): void
    {
        foreach (['model' => 'default model', 'small_model' => 'small model'] as $key => $what) {
            $reference = $document[$key] ?? null;

            if (! is_string($reference) || $reference === '') {
                throw OpenCodeException::invalidConfiguration(sprintf(
                    'it configures no "%s". The %s must be chosen explicitly: an unconfigured small model makes '
                        .'OpenCode\'s own title generation consume the engineering model.',
                    $key,
                    $what,
                ));
            }

            [$provider] = self::requireResolvableModel($reference, $providers, 'the '.$what);

            if (! $policies->allows('provider.use', $provider)) {
                throw OpenCodeException::unapprovedProvider($provider);
            }
        }
    }

    /**
     * Refuse MCP servers, plugins and integrations the policies do not allow.
     *
     * @throws OpenCodeException
     */
    private static function requireControlledIntegrations(array $document, PolicyRules $policies): void
    {
        foreach (['mcp' => 'mcp.use', 'plugin' => 'plugin.use'] as $key => $action) {
            $declared = $document[$key] ?? [];

            if (! is_array($declared)) {
                throw OpenCodeException::invalidConfiguration(sprintf('its "%s" is not a list or an object', $key));
            }

            foreach ($declared as $id => $value) {
                $name = array_is_list($declared) ? (string) $value : (string) $id;

                if (! $policies->allows($action, $name)) {
                    throw OpenCodeException::uncontrolledIntegration($key, $name);
                }
            }
        }
    }

    /**
     * Refuse agent permission rules whose *ordering* lifts a mandatory
     * restriction.
     *
     * Mandatory restrictions are policies, and policies cannot be out-ordered,
     * so this never changes what the runtime enforces. What it catches is an
     * administrator writing `{"git push *": "deny", "*": "allow"}` and
     * believing the first rule means something: it does not, and the
     * configuration says the opposite of what its author meant.
     *
     * @param  array<string, array<string, mixed>>  $agents
     *
     * @throws OpenCodeException
     */
    private static function requirePermissionOrdering(array $agents): void
    {
        foreach ($agents as $id => $agent) {
            $permission = $agent['permission'] ?? [];

            if (! is_array($permission)) {
                throw OpenCodeException::invalidAgentConfiguration((string) $id, 'its "permission" is not an object');
            }

            foreach (array_keys($permission) as $action) {
                if (! in_array($action, self::PERMISSION_ACTIONS, true)) {
                    throw OpenCodeException::unsupportedPermissionAction((string) $id, (string) $action);
                }
            }

            foreach (self::DENIED_TOOL_USE as $resource) {
                [$action, $operation] = array_pad(explode(':', $resource, 2), 2, '');

                $rules = $permission[$action] ?? null;

                if (is_array($rules) && PolicyRules::effectOfRules($rules, $operation) === 'allow') {
                    throw OpenCodeException::permissionOrdering((string) $id, $action, $operation);
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    */

    /**
     * Refuse a document carrying an actual credential rather than a reference.
     *
     * Two checks, because either alone is defeatable: a key that is obviously
     * a secret must hold exactly an environment reference and nothing else,
     * and no value anywhere may look like a real provider key.
     *
     * @throws OpenCodeException
     */
    private static function requireNoLiteralCredentials(array $document, string $path = ''): void
    {
        foreach ($document as $key => $value) {
            $here = $path === '' ? (string) $key : $path.'.'.$key;

            if (is_array($value)) {
                self::requireNoLiteralCredentials($value, $here);

                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            if (preg_match(self::CREDENTIAL_SHAPES, $value) === 1) {
                throw OpenCodeException::literalCredential($here, 'its value looks like an actual provider credential');
            }

            if (preg_match(self::SECRET_BEARING, (string) $key) === 1
                && preg_match('/^\{env:[A-Z][A-Z0-9_]*\}$/', $value) !== 1) {
                throw OpenCodeException::literalCredential($here, 'a credential field may only hold an "{env:NAME}" reference');
            }
        }
    }

    /**
     * Require every credential name the document refers to to be a permitted
     * engineering credential.
     *
     * This is what keeps the Factory's own secrets out of the engineering
     * runtime by construction. A provider that asks for OPENAI_API_KEY or
     * ANTHROPIC_API_KEY is refused here, not accommodated: those are names the
     * dev container tooling removes from every subprocess environment, and
     * that prohibition is not relaxed to make engineering work convenient.
     *
     * @param  array<string, array<string, mixed>>  $providers
     * @param  array<int, string>  $permitted
     *
     * @throws OpenCodeException
     */
    private static function requirePermittedCredentials(array $document, array $providers, array $permitted): void
    {
        foreach (self::referencedCredentials($document, $providers) as $name => $where) {
            if (! in_array($name, $permitted, true)) {
                throw OpenCodeException::unpermittedCredential($name, $where);
            }
        }
    }

    /**
     * Every credential name this document refers to, and where.
     *
     * Both native mechanisms: the `providers.<id>.env` declaration, which is
     * how OpenCode knows a provider needs a key, and `{env:NAME}` substitution,
     * which is how the value gets there without being written down.
     *
     * @param  array<string, array<string, mixed>>  $providers
     * @return array<string, string>
     */
    private static function referencedCredentials(array $document, array $providers): array
    {
        $referenced = [];

        foreach ($providers as $id => $provider) {
            foreach ((array) ($provider['env'] ?? []) as $name) {
                $referenced[(string) $name] = sprintf('providers.%s.env', $id);
            }
        }

        $walk = function (array $node, string $path) use (&$walk, &$referenced): void {
            foreach ($node as $key => $value) {
                $here = $path === '' ? (string) $key : $path.'.'.$key;

                if (is_array($value)) {
                    $walk($value, $here);
                } elseif (is_string($value) && preg_match_all('/\{env:([A-Za-z_][A-Za-z0-9_]*)\}/', $value, $matches) > 0) {
                    foreach ($matches[1] as $name) {
                        $referenced[$name] ??= $here;
                    }
                }
            }
        };

        $walk($document, '');

        return $referenced;
    }

    /*
    |--------------------------------------------------------------------------
    | Reading the validated document
    |--------------------------------------------------------------------------
    */

    /** The document itself, in administrator order. */
    public function document(): array
    {
        return $this->document;
    }

    /** @return array<int, string> */
    public function providerIds(): array
    {
        return array_map(strval(...), array_keys((array) $this->document['providers']));
    }

    /** @return array<int, string> */
    public function agentIds(): array
    {
        return array_map(strval(...), array_keys((array) $this->document['agent']));
    }

    /** @return array<int, string> */
    public function agentIdsInMode(string $mode): array
    {
        $ids = [];

        foreach ((array) $this->document['agent'] as $id => $agent) {
            $declared = (string) ($agent['mode'] ?? '');

            if ($declared === $mode || $declared === 'all') {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    public function defaultModel(): string
    {
        return (string) $this->document['model'];
    }

    public function smallModel(): string
    {
        return (string) $this->document['small_model'];
    }

    /** The model one agent uses, or null when it inherits the default. */
    public function modelForAgent(string $agent): ?string
    {
        $model = ((array) $this->document['agent'])[$agent]['model'] ?? null;

        return is_string($model) ? $model : null;
    }

    /**
     * The endpoint one provider is configured to talk to, or null when it
     * declares none and uses its package's own.
     *
     * Read by name, because `settings` also carries the `{env:…}` API key
     * reference and nothing outside this method has any business with the rest
     * of that object.
     */
    public function endpointFor(string $provider): ?string
    {
        $endpoint = ((array) $this->document['providers'])[$provider]['settings']['baseURL'] ?? null;

        return is_string($endpoint) && $endpoint !== '' ? $endpoint : null;
    }

    /**
     * The models one provider declares, as model id => declared variant ids.
     *
     * What a running runtime must have resolved for that provider, in the
     * shape the comparison needs. Nothing about a model's prices,
     * capabilities or limits is here: readiness does not ask about those, and
     * a running runtime that reported different ones would not be less ready.
     *
     * @return array<string, array<int, string>>
     */
    public function modelsFor(string $provider): array
    {
        $declared = ((array) $this->document['providers'])[$provider]['models'] ?? null;

        if (! is_array($declared)) {
            return [];
        }

        $models = [];

        foreach ($declared as $model => $definition) {
            $variants = [];

            foreach (is_array($definition) && is_array($definition['variants'] ?? null) ? $definition['variants'] : [] as $variant) {
                $id = is_array($variant) ? ($variant['id'] ?? null) : null;

                if (is_string($id) && $id !== '') {
                    $variants[] = $id;
                }
            }

            $models[(string) $model] = $variants;
        }

        return $models;
    }

    public function policies(): PolicyRules
    {
        return PolicyRules::fromDocument($this->document);
    }

    /**
     * Every credential name this configuration refers to.
     *
     * @return array<int, string>
     */
    public function credentialNames(): array
    {
        return array_keys(self::referencedCredentials($this->document, (array) $this->document['providers']));
    }

    /**
     * The credential names one provider needs.
     *
     * @return array<int, string>
     */
    public function credentialNamesFor(string $provider): array
    {
        $declared = ((array) $this->document['providers'])[$provider] ?? null;

        if (! is_array($declared)) {
            return [];
        }

        $names = array_values(array_filter(
            array_map(strval(...), (array) ($declared['env'] ?? [])),
            fn (string $name) => $name !== '',
        ));

        foreach (self::referencedCredentials(['providers' => [$provider => $declared]], [$provider => $declared]) as $name => $_) {
            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    /**
     * The providers an invocation of one primary agent can reach.
     *
     * Deliberately a simple, explicit superset rather than a dependency graph.
     * A primary agent's own model is reachable; so is every permitted
     * subagent's model, every model those subagents can themselves delegate
     * to, the default model, and the small model OpenCode uses internally for
     * title generation. Because a subagent may invoke another subagent — the
     * study demonstrated depth 2 — every declared subagent counts.
     *
     * @return array<int, string>
     */
    public function providersReachableFrom(?string $primaryAgent = null): array
    {
        $references = [$this->defaultModel(), $this->smallModel()];

        if ($primaryAgent !== null) {
            $references[] = $this->modelForAgent($primaryAgent) ?? $this->defaultModel();

            foreach ($this->agentIdsInMode('subagent') as $subagent) {
                $references[] = $this->modelForAgent($subagent) ?? $this->defaultModel();
            }
        } else {
            foreach ($this->agentIds() as $agent) {
                $references[] = $this->modelForAgent($agent) ?? $this->defaultModel();
            }
        }

        $providers = [];

        foreach (array_unique($references) as $reference) {
            $providers[] = explode('/', (string) $reference, 2)[0];
        }

        return array_values(array_unique($providers));
    }

    /**
     * Every provider an invocation of one primary agent could use.
     *
     * Wider than {@see self::providersReachableFrom()}, which follows the
     * models this document names. A runtime can be led to another provider the
     * policies allow, so those count as well unless what they authenticate with
     * is withheld: an invocation is given the credentials of the providers it
     * reaches and no others. One that declares no credential, shares one, or is
     * allowed without being declared has nothing withheld from it.
     *
     * The set is complete because an exception to the mandatory denial has to
     * name one provider exactly.
     *
     * @param  string|null  $selected  The provider of a model chosen in place of the agent's own.
     * @return array<int, string>
     */
    public function providersUsableBy(string $primaryAgent, ?string $selected = null): array
    {
        $reachable = $this->providersReachableFrom($primaryAgent);
        $delivered = array_merge(...array_map($this->credentialNamesFor(...), $reachable));
        $policies = $this->policies();
        $usable = [...$reachable, ...($selected === null ? [] : [$selected])];

        foreach ([...$this->providerIds(), ...array_column($policies->all(), 'resource')] as $provider) {
            $credentials = $this->credentialNamesFor($provider);

            if (! self::isWildcard($provider)
                && $policies->allows('provider.use', $provider)
                && ($credentials === [] || array_intersect($credentials, $delivered) !== [])) {
                $usable[] = $provider;
            }
        }

        return array_values(array_unique($usable));
    }

    /*
    |--------------------------------------------------------------------------
    | Identity
    |--------------------------------------------------------------------------
    */

    /**
     * The exact bytes the Factory installs into a prepared container.
     *
     * Re-encoded from the decoded document rather than copied verbatim, so
     * that the installed digest describes the *configuration* and not the
     * administrator's indentation.
     */
    public function canonical(): string
    {
        return (string) json_encode(
            $this->document,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        )."\n";
    }

    /** SHA-256 of exactly those bytes. */
    public function installedDigest(): string
    {
        return hash('sha256', $this->canonical());
    }

    /**
     * A deterministic fingerprint of the intended non-secret configuration.
     *
     * Everything that can influence engineering behaviour: providers and their
     * endpoints, models, variants, capabilities, prices, agents and their
     * instructions, subagents, permissions, policies, default and small model
     * selection, and the runtime isolation settings supplied by the caller.
     *
     * Document order is preserved and *nothing is sorted*, because order is
     * semantically significant in this document: permission and policy rules
     * are last-match-wins, so reordering them changes what the runtime does.
     * Canonicalising them would produce a fingerprint that is stable across a
     * change in meaning, which is the one thing a fingerprint must not do.
     *
     * No secret value and no hash of a secret value is in it. The document
     * holds credential *names* only, so rotating a key changes nothing here —
     * a rotation is not a configuration change.
     *
     * It is a fingerprint of the configuration the Factory intends to install,
     * not of the effective configuration a running OpenCode resolves. Until a
     * server has reported the latter, the two are different claims.
     *
     * @param  array<string, mixed>  $runtime  Non-secret runtime isolation settings.
     */
    public function fingerprint(array $runtime = []): string
    {
        return hash('sha256', (string) json_encode([
            'documents' => ['opencode.json' => $this->document],
            'runtime' => $runtime,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /*
    |--------------------------------------------------------------------------
    | Model references
    |--------------------------------------------------------------------------
    */

    /**
     * Split and check one native model reference, "provider/model[#variant]".
     *
     * @param  array<string, array<string, mixed>>  $providers
     * @return array{0: string, 1: string, 2: string|null}
     *
     * @throws OpenCodeException
     */
    private static function requireResolvableModel(string $reference, array $providers, string $where): array
    {
        [$body, $variant] = array_pad(explode('#', $reference, 2), 2, null);
        [$provider, $model] = array_pad(explode('/', (string) $body, 2), 2, null);

        if ($provider === null || $model === null || $provider === '' || $model === '') {
            throw OpenCodeException::unresolvableModel($reference, $where, 'it is not written as "provider/model"');
        }

        if (! isset($providers[$provider])) {
            throw OpenCodeException::unresolvableModel($reference, $where, sprintf(
                'no provider [%s] is declared', $provider,
            ));
        }

        if (! isset($providers[$provider]['models'][$model])) {
            throw OpenCodeException::unresolvableModel($reference, $where, sprintf(
                'provider [%s] declares no model [%s]', $provider, $model,
            ));
        }

        $variants = $providers[$provider]['models'][$model]['variants'] ?? null;

        if ($variant !== null && is_array($variants) && $variants !== []) {
            $declared = array_map(fn ($v) => is_array($v) ? (string) ($v['id'] ?? '') : '', $variants);

            if (! in_array($variant, $declared, true)) {
                throw OpenCodeException::unresolvableModel($reference, $where, sprintf(
                    'model [%s] declares no variant [%s]', $model, $variant,
                ));
            }
        }

        return [$provider, $model, $variant];
    }
}
