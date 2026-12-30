<?php

namespace App\OpenCode;

/**
 * One verified OpenCode executable in the Factory's host artifact cache.
 *
 * It exists only for an artifact that was downloaded, matched its approved
 * archive digest, extracted safely and then had its own executable digest
 * recorded. A download that failed any of those produces an OpenCodeException
 * and no cache entry: nothing partial is ever published.
 *
 * Two digests, deliberately kept apart. The archive digest is what the release
 * publishes and what authorises the download; the executable digest is what the
 * extracted file hashes to, and it is the one every installed runtime is later
 * verified against. Conflating them would mean verifying an installation
 * against a number that describes a tarball.
 */
final readonly class CachedArtifact
{
    public function __construct(
        public string $version,
        public DistributionTarget $target,
        /** The release asset this came out of. */
        public string $asset,
        /** SHA-256 of the release archive, as approved. */
        public string $archiveSha256,
        /** SHA-256 of the extracted executable. */
        public string $executableSha256,
        /** Absolute path of the extracted executable on the Factory host. */
        public string $path,
        /** Its size in bytes — about 268 MB for v2.7.0. */
        public int $bytes,
        /** When it was acquired, as an ISO-8601 string. */
        public string $acquiredAt,
    ) {}

    /** The manifest kept beside the executable in the cache. */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'target' => $this->target->name(),
            'asset' => $this->asset,
            'archive_sha256' => $this->archiveSha256,
            'executable_sha256' => $this->executableSha256,
            'bytes' => $this->bytes,
            'acquired_at' => $this->acquiredAt,
        ];
    }

    /**
     * Rebuild one from its manifest, or null when the manifest does not
     * describe a usable artifact.
     *
     * Deliberately tolerant of a manifest it cannot use: a cache entry that
     * cannot be read is a cache miss, not a failure, because the artifact can
     * always be obtained again.
     */
    public static function fromArray(array $manifest, string $path): ?self
    {
        $version = (string) ($manifest['version'] ?? '');
        $target = (string) ($manifest['target'] ?? '');
        $archive = strtolower((string) ($manifest['archive_sha256'] ?? ''));
        $executable = strtolower((string) ($manifest['executable_sha256'] ?? ''));

        if ($version === ''
            || ! in_array($target, DistributionTarget::supported(), true)
            || preg_match('/^[0-9a-f]{64}$/', $archive) !== 1
            || preg_match('/^[0-9a-f]{64}$/', $executable) !== 1) {
            return null;
        }

        return new self(
            version: $version,
            target: DistributionTarget::parse($target),
            asset: (string) ($manifest['asset'] ?? ''),
            archiveSha256: $archive,
            executableSha256: $executable,
            path: $path,
            bytes: (int) ($manifest['bytes'] ?? 0),
            acquiredAt: (string) ($manifest['acquired_at'] ?? ''),
        );
    }
}
