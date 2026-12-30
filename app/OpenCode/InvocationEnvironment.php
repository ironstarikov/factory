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
 * Invocation-scoped delivery bounds a credential's lifetime and its blast
 * radius to one container. It does not hide it: every process in that
 * container running as the development user can read /proc/<pid>/environ, and
 * that includes repository-controlled code the engineering runtime executes.
 * That is stated here, in the README, and in the inspection output.
 */
final readonly class InvocationEnvironment
{
    public function __construct(
        /** Non-secret runtime settings, as name => value. @var array<string, string> */
        public array $settings,
        /** Names neutralised with an empty value. @var array<int, string> */
        public array $cleared,
        /** The selected engineering credentials. */
        public EngineeringCredentials $credentials,
        /** Where the native state directories live inside the container. @var array<string, string> */
        public array $state,
    ) {}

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

        return $this->credentials->variables();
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
        ];
    }

    public function __debugInfo(): array
    {
        return $this->describe();
    }
}
