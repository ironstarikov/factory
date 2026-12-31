<?php

namespace App\OpenCode;

/**
 * The engineering provider credentials one authorised invocation needs.
 *
 * Resolution is deliberately simple and explicit: the native configuration
 * says which providers an invocation can reach and which environment variable
 * each of them wants, administrator-controlled mappings say where the value
 * comes from on the Factory host, and this is the result. There is no
 * permission graph, no provider dependency resolution and no secret
 * management platform — and no path by which "every secret in the Factory
 * environment" could be forwarded, because only names the configuration
 * actually refers to are ever looked up.
 *
 * Values live in a private property and leave through one accessor, used by
 * the one caller that delivers them to "docker exec" by name. Nothing else
 * reads them: describe() reports presence, never a value, and __debugInfo()
 * makes sure a var_dump in a stack trace cannot print one either.
 */
final readonly class EngineeringCredentials
{
    private function __construct(
        /** The providers this invocation may reach. @var array<int, string> */
        public array $providers,
        /** Every credential name those providers need. @var array<int, string> */
        public array $names,
        /** @var array<string, string> name => value */
        private array $values,
        /** Names with no value configured on this host. @var array<int, string> */
        public array $missing,
        /** Where each name's value is read from. @var array<string, string> */
        public array $sources,
    ) {}

    /**
     * No credentials at all.
     *
     * For operations that talk to an already-running server rather than
     * starting one. An API request authenticates with the invocation's server
     * password and needs no provider key whatever, so delivering one would
     * widen a credential's exposure to every short-lived transport process for
     * no reason: the server already holds the keys it needs, in its own
     * environment, for as long as it runs and no longer.
     */
    public static function none(): self
    {
        return new self(providers: [], names: [], values: [], missing: [], sources: []);
    }

    /**
     * Resolve the credentials one invocation needs.
     *
     * An explicit approved provider set is a *check*, not a filter. It used to
     * be intersected with the reachable set, which quietly produced an
     * apparently complete credential selection that was missing a provider the
     * native configuration requires — the primary agent's own model, a
     * reachable subagent's, the default model or the small model OpenCode uses
     * internally for title generation. The resulting invocation would have
     * started and then failed somewhere inside a model call, which is exactly
     * the failure this class exists to move earlier. So a selection that
     * excludes a required provider is refused here instead, and the resolved
     * set is always what the configuration requires.
     *
     * The selected agent is checked against the declared primary agents for
     * the same reason: an unknown identifier silently resolved to "the default
     * model and every declared subagent", which is not the invocation anybody
     * asked for.
     *
     * Reachability itself stays the deliberately conservative superset
     * described on providersReachableFrom(); there is no dependency graph
     * here. Which providers a running server *actually* resolves is a separate
     * claim, and establishing it belongs to the server lifecycle.
     *
     * @param  array<string, string>  $mappings  Credential name => host variable name.
     * @param  string|null  $agent  The selected primary agent, or null for every declared agent.
     * @param  array<int, string>|null  $approved  An explicit administrator-approved provider set, when one is given.
     *
     * @throws OpenCodeException
     */
    public static function resolve(
        NativeConfiguration $configuration,
        array $mappings,
        ?string $agent = null,
        ?array $approved = null,
    ): self {
        if ($agent !== null && ! in_array($agent, $configuration->agentIdsInMode('primary'), true)) {
            throw OpenCodeException::unknownPrimaryAgent($agent, $configuration->agentIdsInMode('primary'));
        }

        $reachable = $configuration->providersReachableFrom($agent);

        if ($approved !== null) {
            foreach ($approved as $provider) {
                if (! in_array($provider, $configuration->providerIds(), true)) {
                    throw OpenCodeException::unapprovedProvider((string) $provider);
                }
            }

            $excluded = array_values(array_diff($reachable, array_map(strval(...), $approved)));

            if ($excluded !== []) {
                throw OpenCodeException::inconsistentProviderSelection($excluded, $agent);
            }
        }

        $names = [];

        foreach ($reachable as $provider) {
            foreach ($configuration->credentialNamesFor($provider) as $name) {
                $names[$name] = true;
            }
        }

        $values = [];
        $missing = [];
        $sources = [];

        foreach (array_keys($names) as $name) {
            $source = $mappings[$name] ?? null;

            if ($source === null) {
                throw OpenCodeException::unmappedCredential($name);
            }

            $sources[$name] = $source;
            $value = self::hostValue($source);

            $value === null ? $missing[] = $name : $values[$name] = $value;
        }

        return new self(
            providers: array_values($reachable),
            names: array_keys($names),
            values: $values,
            missing: $missing,
            sources: $sources,
        );
    }

    /**
     * Fail unless every credential this invocation needs has a value.
     *
     * Before any model executes, deliberately: a provider key that is absent
     * is an operational failure an administrator can act on, and discovering
     * it halfway through an invocation is not.
     *
     * @throws OpenCodeException
     */
    public function requireComplete(): void
    {
        if ($this->missing !== []) {
            throw OpenCodeException::missingCredentials($this->missing, $this->sources);
        }
    }

    /**
     * The variables to deliver, as name => value.
     *
     * The one way a value leaves this object. Its caller puts it in the
     * environment of the Docker *client* process and names the variable on the
     * command line — never the value.
     *
     * @return array<string, string>
     */
    public function variables(): array
    {
        return $this->values;
    }

    /**
     * What an operator may be shown: which credentials are needed, and whether
     * this host has each of them. Never a value, never a fragment of one.
     *
     * @return array<string, string>
     */
    public function describe(): array
    {
        $described = [];

        foreach ($this->names as $name) {
            $described[$name] = in_array($name, $this->missing, true) ? 'absent' : 'present';
        }

        return $described;
    }

    /** @return array<int, string> */
    public function present(): array
    {
        return array_values(array_diff($this->names, $this->missing));
    }

    public function complete(): bool
    {
        return $this->missing === [];
    }

    /** Keep values out of var_dump, print_r and any stack trace that renders one. */
    public function __debugInfo(): array
    {
        return [
            'providers' => $this->providers,
            'names' => $this->names,
            'values' => '[redacted]',
            'missing' => $this->missing,
        ];
    }

    /**
     * One host variable's value, or null.
     *
     * Read from the process environment the same way the dev container tooling
     * enumerates it, so a value exported by a supervisor, a systemd unit or a
     * ".env" file is found identically.
     */
    private static function hostValue(string $name): ?string
    {
        foreach ([$_SERVER, $_ENV] as $source) {
            if (array_key_exists($name, $source) && is_string($source[$name]) && $source[$name] !== '') {
                return $source[$name];
            }
        }

        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
