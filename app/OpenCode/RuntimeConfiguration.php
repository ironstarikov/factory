<?php

namespace App\OpenCode;

/**
 * The OpenCode configuration one workspace has, as established by looking at
 * it.
 *
 * It exists only for a configuration that is actually installed in the
 * container, hashes to what this workspace recorded, and sits beside an
 * installed runtime whose own digest was verified. A record on its own never
 * produces one of these, for the same reason an installation manifest never
 * produces an InstalledRuntime: a record of something that happened is not
 * evidence that it is still true.
 *
 * Two different identities are kept apart deliberately and never conflated:
 *
 * - The **installed configuration digest** is the SHA-256 of the exact bytes
 *   at /etc/opencode/opencode.json, which is what proves the file in the
 *   container is the file the Factory put there.
 * - The **configuration fingerprint** is a deterministic hash of the intended
 *   non-secret configuration — providers, models, prices, agents,
 *   instructions, permissions, policies, isolation settings. It identifies
 *   *what was configured*, survives reformatting, and does not move when an
 *   API key is rotated.
 *
 * Neither is a fingerprint of the effective runtime configuration. OpenCode
 * resolves that itself, and only a running server can report it; until one
 * has, this says what was installed and nothing more.
 *
 * The executable's version and digest are carried as separate runtime identity
 * fields, because the runtime and its configuration have separate lifecycles:
 * a workspace's executable is pinned and its configuration may be deliberately
 * updated.
 */
final readonly class RuntimeConfiguration
{
    public function __construct(
        public string $workspaceId,
        public string $containerId,
        /** The installed OpenCode version — runtime identity, not configuration. */
        public string $version,
        /** SHA-256 of the installed executable — runtime identity, not configuration. */
        public string $executableSha256,
        /** Where the configuration is installed inside the container. */
        public string $systemPath,
        /** SHA-256 of the installed configuration file's exact bytes. */
        public string $configurationDigest,
        /** Deterministic fingerprint of the intended non-secret configuration. */
        public string $fingerprint,
        /** The native runtime state directories, as name => absolute container path. @var array<string, string> */
        public array $state,
        /** Approved provider identifiers. @var array<int, string> */
        public array $providers,
        /** Configured agent identifiers, as id => mode. @var array<string, string> */
        public array $agents,
        public string $defaultModel,
        public string $smallModel,
        /** When the configuration was installed, as an ISO-8601 string. */
        public string $installedAt,
        /** What was verified, in the order it was verified. @var array<int, string> */
        public array $verified = [],
        /** Whether this describes a configuration that was already installed. */
        public bool $reused = false,
    ) {}

    /** The record kept beside the workspace, outside the repository checkout. */
    public function toArray(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => $this->containerId,
            'version' => $this->version,
            'executable_sha256' => $this->executableSha256,
            'system_path' => $this->systemPath,
            'configuration_sha256' => $this->configurationDigest,
            'fingerprint' => $this->fingerprint,
            'state' => $this->state,
            'providers' => $this->providers,
            'agents' => $this->agents,
            'default_model' => $this->defaultModel,
            'small_model' => $this->smallModel,
            'configured_at' => $this->installedAt,
        ];
    }

    /** The same configuration, said to have been found rather than installed. */
    public function asReused(array $verified): self
    {
        return new self(
            workspaceId: $this->workspaceId,
            containerId: $this->containerId,
            version: $this->version,
            executableSha256: $this->executableSha256,
            systemPath: $this->systemPath,
            configurationDigest: $this->configurationDigest,
            fingerprint: $this->fingerprint,
            state: $this->state,
            providers: $this->providers,
            agents: $this->agents,
            defaultModel: $this->defaultModel,
            smallModel: $this->smallModel,
            installedAt: $this->installedAt,
            verified: $verified,
            reused: true,
        );
    }

    public function shortContainerId(): string
    {
        return substr($this->containerId, 0, 12);
    }
}
