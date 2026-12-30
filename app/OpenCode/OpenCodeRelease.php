<?php

namespace App\OpenCode;

/**
 * The one OpenCode release this Factory is approved to install.
 *
 * It is read from "config/factory.php" and validated there and then: an exact
 * version, a closed set of distribution targets, one archive name and one
 * 64-character SHA-256 digest each, and a download location that has to begin
 * with one of the approved distribution sources.
 *
 * There is no resolution step. The Factory does not ask opencode.ai what the
 * latest version is, does not read a "dist-tag", and does not accept a version,
 * URL or digest from a Factory Request, a repository checkout or a command
 * argument. Changing the approved release means changing administrator-owned
 * configuration, deliberately.
 */
final readonly class OpenCodeRelease
{
    public function __construct(
        public string $version,
        /** @var array<string, array{asset: string, sha256: string}> */
        private array $artifacts,
        /** @var array<int, string> */
        private array $sources,
        private string $urlTemplate,
    ) {}

    /**
     * The approved release, as configured.
     *
     * @throws OpenCodeException
     */
    public static function approved(): self
    {
        $version = trim((string) config('factory.opencode.version'));

        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $version) !== 1) {
            throw OpenCodeException::invalidVersion($version);
        }

        $releases = config('factory.opencode.releases');
        $artifacts = is_array($releases) ? ($releases[$version] ?? null) : null;

        if (! is_array($artifacts) || $artifacts === []) {
            throw OpenCodeException::unapprovedVersion($version);
        }

        $sources = array_values(array_filter(
            (array) config('factory.opencode.sources'),
            fn ($source) => is_string($source) && str_starts_with($source, 'https://'),
        ));

        return new self(
            version: $version,
            artifacts: $artifacts,
            sources: $sources,
            urlTemplate: (string) config('factory.opencode.url'),
        );
    }

    /** The distribution targets this release has approved artifacts for. */
    public function targets(): array
    {
        return array_values(array_intersect(DistributionTarget::supported(), array_keys($this->artifacts)));
    }

    /**
     * The approved artifact for one distribution target.
     *
     * @throws OpenCodeException
     */
    public function artifactFor(DistributionTarget $target): ReleaseArtifact
    {
        $name = $target->name();
        $approved = $this->artifacts[$name] ?? null;

        if (! is_array($approved) || blank($approved['asset'] ?? null) || blank($approved['sha256'] ?? null)) {
            throw OpenCodeException::missingIntegrityInformation($this->version, $name);
        }

        $asset = (string) $approved['asset'];
        $sha256 = strtolower((string) $approved['sha256']);

        // The asset becomes a file name in the cache and the last segment of a
        // URL, so it is held to one plain file name and nothing else.
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $asset) !== 1
            || preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw OpenCodeException::invalidIntegrityInformation($this->version, $name);
        }

        $url = str_replace(
            ['{version}', '{asset}'],
            [$this->version, $asset],
            $this->urlTemplate,
        );

        if (! $this->isApprovedSource($url)) {
            throw OpenCodeException::unapprovedSource($this->version, $name);
        }

        return new ReleaseArtifact(
            version: $this->version,
            target: $target,
            asset: $asset,
            sha256: $sha256,
            url: $url,
        );
    }

    /**
     * Whether one location is inside an approved distribution source.
     *
     * A prefix match on an "https://" source, with the substituted values
     * checked for anything that could walk out of it. The Factory downloads
     * from the official release location or from nowhere.
     */
    private function isApprovedSource(string $url): bool
    {
        if (str_contains($url, '..') || str_contains($url, '{') || str_contains($url, '@')) {
            return false;
        }

        foreach ($this->sources as $source) {
            if (str_starts_with($url, $source)) {
                return true;
            }
        }

        return false;
    }
}
