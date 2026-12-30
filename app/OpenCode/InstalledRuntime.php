<?php

namespace App\OpenCode;

/**
 * The OpenCode runtime one workspace has, as established by looking at it.
 *
 * It exists only for an executable that is actually in the container, hashes
 * to what this workspace recorded, and reported the expected version when the
 * development user ran it. A manifest on its own never produces one of these:
 * a record that an installation happened is not evidence that an executable
 * still exists or still matches.
 *
 * The identity it carries is what pins a workspace's runtime: the workspace,
 * the container, the version, the distribution target and the executable's
 * SHA-256. Future native session data may depend on the version, so nothing
 * upgrades a workspace that already has one.
 *
 * It is a plain object. There is no runtime installation table and no
 * installation state machine; the record is one small JSON manifest beside the
 * workspace, outside the repository checkout.
 */
final readonly class InstalledRuntime
{
    public function __construct(
        public string $workspaceId,
        /** The development container this runtime is installed in, as Docker reports it. */
        public string $containerId,
        public string $version,
        public DistributionTarget $target,
        /** SHA-256 of the installed executable, re-read from the container. */
        public string $executableSha256,
        /** Where it is inside the container. */
        public string $path,
        /** The development user that ran it. */
        public string $developmentUser,
        /** When it was installed, as an ISO-8601 string. */
        public string $installedAt,
        /**
         * The release asset it was installed from, when the record says.
         *
         * Older records predate it. A missing value is reported as a
         * limitation and never substituted with a guess: provenance that was
         * not recorded cannot be reconstructed from what is in the container,
         * because the extracted executable's digest says nothing about which
         * archive it came out of.
         */
        public ?string $asset = null,
        /** SHA-256 of the release archive it was installed from, when the record says. */
        public ?string $archiveSha256 = null,
        /**
         * What was verified, in the order it was verified.
         *
         * @var array<int, string>
         */
        public array $verified = [],
        /** Whether this describes an installation that was already there. */
        public bool $reused = false,
    ) {}

    /** The record kept beside the workspace. */
    public function toArray(): array
    {
        return [
            'workspace_id' => $this->workspaceId,
            'container_id' => $this->containerId,
            'version' => $this->version,
            'target' => $this->target->name(),
            'executable_sha256' => $this->executableSha256,
            'path' => $this->path,
            'development_user' => $this->developmentUser,
            'installed_at' => $this->installedAt,
            'asset' => $this->asset,
            'archive_sha256' => $this->archiveSha256,
        ];
    }

    /** The same object, said to have been found rather than installed. */
    public function asReused(array $verified): self
    {
        return new self(
            workspaceId: $this->workspaceId,
            containerId: $this->containerId,
            version: $this->version,
            target: $this->target,
            executableSha256: $this->executableSha256,
            path: $this->path,
            developmentUser: $this->developmentUser,
            installedAt: $this->installedAt,
            asset: $this->asset,
            archiveSha256: $this->archiveSha256,
            verified: $verified,
            reused: true,
        );
    }

    public function shortContainerId(): string
    {
        return substr($this->containerId, 0, 12);
    }
}
