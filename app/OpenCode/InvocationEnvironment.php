<?php

namespace App\OpenCode;

/**
 * The environment one authorised engineering invocation runs with.
 *
 * Three parts, kept apart because they are answerable to different rules:
 *
 * - **Settings** are non-secret and may be displayed: the isolated native
 *   state locations, the switches that keep the runtime from updating itself,
 *   from reading repository-controlled runtime configuration, and from
 *   fetching anything at startup.
 * - **Cleared** names are variables the container may already have and the
 *   Factory will not let through: ambient OpenCode configuration discovery
 *   settings, ambient provider credentials, ambient GitHub authentication.
 *   "docker exec" inherits the container's own environment, so an unwanted
 *   variable has to be *overridden*, not merely left unset. Each is delivered
 *   with an empty value that is hard-coded here — never read from the Factory
 *   host — so neutralising a name can never forward one.
 * - **Credentials** are the explicitly selected engineering provider keys. They
 *   are delivered by name through the Docker client's own environment and
 *   appear in no argument list, no file and no log.
 *
 * A fourth part exists only while a server is being started: the
 * **server password**. It is not a provider credential and is not configured
 * anywhere — it is generated for one invocation, travels the same secret
 * channel the credentials do, and is deliberately absent from everything this
 * object will show an operator.
 *
 * A fifth exists only for an invocation authorised to publish: the
 * **repository token**, kept apart from the provider credentials, under a name
 * that is cleared for every other invocation.
 *
 * Invocation-scoped delivery bounds a credential's lifetime and its blast
 * radius to one container. It does not hide it: every process in that
 * container running as the development user can read /proc/<pid>/environ, and
 * that includes repository-controlled code the engineering runtime executes.
 * That is stated here, in the README, and in the inspection output.
 */
final readonly class InvocationEnvironment
{
    /** The native server authentication variable, which the lifecycle supplies itself. */
    public const SERVER_PASSWORD = 'OPENCODE_SERVER_PASSWORD';

    public function __construct(
        /** Non-secret runtime settings, as name => value. @var array<string, string> */
        public array $settings,
        /** Names neutralised with an empty value. @var array<int, string> */
        public array $cleared,
        /** The selected engineering credentials. */
        public EngineeringCredentials $credentials,
        /** Where the native state directories live inside the container. @var array<string, string> */
        public array $state,
        /**
         * The invocation-scoped OpenCode server password, when one has been
         * generated.
         *
         * Private on purpose: there is no accessor, "describe()" never shows
         * it, "__debugInfo()" never shows it, and the only way out of this
         * object is "secrets()", whose whole contract is that its values are
         * delivered by name and never written down.
         */
        private ?string $serverPassword = null,
        /** The permission to publish, and with it the repository's token, when one was granted. */
        private ?PublishingGrant $publishing = null,
    ) {}

    /**
     * The same environment, able to publish.
     *
     * The token is neither a provider credential nor configured anywhere, so it
     * does not travel as one. Its name moves off the cleared list for the same
     * reason the server password's does.
     *
     * @throws OpenCodeException
     */
    public function withPublishing(PublishingGrant $publishing): self
    {
        $settings = $publishing->settings();

        foreach ([PublishingGrant::TOKEN, ...array_keys($settings)] as $name) {
            if (array_key_exists($name, $this->settings) || array_key_exists($name, $this->credentials->variables())) {
                throw OpenCodeException::conflictingEnvironmentName($name, 'authorised publishing delivers it');
            }
        }

        return new self(
            settings: $this->settings + $settings,
            cleared: array_values(array_diff($this->cleared, [PublishingGrant::TOKEN])),
            credentials: $this->credentials,
            state: $this->state,
            serverPassword: $this->serverPassword,
            publishing: $publishing,
        );
    }

    /**
     * The same environment, carrying one generated server password.
     *
     * The password is delivered as OPENCODE_SERVER_PASSWORD, which is on the
     * cleared list precisely so that an ambient one can never reach a
     * Factory-started runtime. Supplying the Factory's own therefore has to
     * take the name *off* that list: a name delivered twice, once empty and
     * once with a value, is decided by argument order, and a server
     * lifecycle that depends on argument order is not a lifecycle. So the
     * name moves from one channel to the other rather than appearing in both.
     *
     * @throws OpenCodeException
     */
    public function withServerPassword(string $password): self
    {
        if ($password === '' || strlen($password) < 32) {
            throw OpenCodeException::invalidServerPassword('it is shorter than the 32 characters a generated one has');
        }

        if (array_key_exists(self::SERVER_PASSWORD, $this->settings)) {
            throw OpenCodeException::invalidServerPassword('the runtime settings already name it, and a setting is delivered inline');
        }

        return new self(
            settings: $this->settings,
            cleared: array_values(array_filter(
                $this->cleared,
                static fn (string $name): bool => $name !== self::SERVER_PASSWORD,
            )),
            credentials: $this->credentials,
            state: $this->state,
            serverPassword: $password,
            publishing: $this->publishing,
        );
    }

    /** Whether a server password has been generated for this invocation. */
    public function hasServerPassword(): bool
    {
        return $this->serverPassword !== null;
    }

    /**
     * The credentials to deliver by name, as name => value.
     *
     * Their values travel in the Docker client's own environment, so they
     * appear in no argument list. A credential mapping can never displace a
     * setting or a cleared name: the names are disjoint by construction —
     * every credential name begins with FACTORY_ENGINEERING_ — and this
     * asserts it rather than trusting it, so no credential mapping can
     * overwrite HOME, PATH, an XDG path or an OPENCODE_* control variable.
     *
     * @return array<string, string>
     *
     * @throws OpenCodeException
     */
    public function secrets(): array
    {
        foreach (array_keys($this->credentials->variables()) as $name) {
            if (array_key_exists($name, $this->settings) || in_array($name, $this->cleared, true)) {
                throw OpenCodeException::invalidCredentialMapping((string) $name, 'it would overwrite a runtime control variable');
            }
        }

        $secrets = $this->credentials->variables();

        if ($this->serverPassword !== null) {
            $secrets[self::SERVER_PASSWORD] = $this->serverPassword;
        }

        if ($this->publishing !== null) {
            $secrets[PublishingGrant::TOKEN] = $this->publishing->token();
        }

        return $secrets;
    }

    /**
     * Everything the container process ends up with, as name => value.
     *
     * Settings and credentials together, which is what the runtime sees. It is
     * *not* how they are delivered: settings are given inline and credentials
     * by name, because a variable the Docker client itself reads — HOME, an
     * XDG path — cannot be taken from the client's own environment without
     * re-pointing the client.
     *
     * @return array<string, string>
     *
     * @throws OpenCodeException
     */
    public function variables(): array
    {
        return array_merge($this->settings, $this->secrets());
    }

    /**
     * What an operator may be shown.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'settings' => $this->settings,
            'cleared' => $this->cleared,
            'credentials' => $this->credentials->describe(),
            // Its presence is operationally meaningful and its value never is.
            'server_password' => $this->serverPassword === null ? 'none generated' : 'generated for this invocation',
            'repository_authentication' => $this->publishing === null ? 'none' : 'delivered for this invocation',
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
