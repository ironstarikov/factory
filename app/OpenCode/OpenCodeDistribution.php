<?php

namespace App\OpenCode;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The Factory's host-side supply of OpenCode executables.
 *
 * One job, done once per host: take the approved release and one distribution
 * target, obtain that artifact from the official release location, prove it is
 * the approved artifact, extract the single executable out of it safely, and
 * publish it into a Factory-owned cache with a manifest describing exactly what
 * it is.
 *
 * It knows nothing about containers, workspaces or Factory Requests. The
 * executable is 268 MB and a host runs many workspaces, so it is verified once
 * here and copied into containers by OpenCodeInstallation — never downloaded
 * per workspace, and never downloaded inside a container.
 *
 * Four rules shape the implementation:
 *
 * - **Nothing is trusted because it arrived.** The archive is verified against
 *   the digest the administrator approved, not against a checksum fetched
 *   alongside it, and a mismatch is discarded rather than retried.
 * - **Nothing incomplete is ever visible.** Downloads and extractions happen on
 *   temporary paths inside the cache and are renamed into place only once
 *   verified, so a concurrent reader sees either a complete verified artifact
 *   or nothing at all.
 * - **Concurrency is handled with one lock file**, the simplest mechanism the
 *   local filesystem offers. No distributed lock, no Redis, no database.
 * - **Nothing is deleted.** Older releases stay in the cache until an
 *   administrator removes them.
 */
class OpenCodeDistribution
{
    /** The verified executable's name inside one cache entry. */
    private const EXECUTABLE = 'opencode';

    /** The manifest kept beside it. */
    private const MANIFEST = 'manifest.json';

    /**
     * Roughly what one release needs on disk: the archive, plus the executable
     * it expands to, plus room to spare. Checked before anything is requested.
     */
    private const REQUIRED_BYTES = 600000000;

    /** The approved release, read from administrator-controlled configuration. */
    public function release(): OpenCodeRelease
    {
        return OpenCodeRelease::approved();
    }

    /**
     * The verified artifact for one target, obtaining it if the cache has none.
     *
     * Returns the cached artifact unchanged when one is already there and still
     * hashes to what its manifest says — which is the normal case on a host
     * that has prepared a workspace before, and the reason a second workspace
     * installs without touching the network.
     *
     * @throws OpenCodeException
     */
    public function fetch(DistributionTarget $target): CachedArtifact
    {
        $release = $this->release();
        $artifact = $release->artifactFor($target);

        try {
            $directory = $this->prepareDirectory($release->version, $target);

            return $this->withLock($directory, $release->version, $target, function () use ($artifact, $directory) {
                // Checked again inside the lock: another process may have
                // published this very artifact while this one was waiting.
                return $this->cachedIn($directory, $artifact)
                    ?? $this->acquire($artifact, $directory);
            });
        } catch (OpenCodeException $e) {
            throw $e->during('acquisition')->forRelease($release->version, $target->name());
        }
    }

    /**
     * What the cache already holds for one target, or null.
     *
     * Verifying rather than trusting, and against two different things. The
     * entry has to be internally consistent — the executable beside the
     * manifest still hashes to what the manifest says — *and* the artifact the
     * manifest describes has to be the one that is approved now: the same
     * version, the same distribution target, the same release asset and the
     * same archive digest.
     *
     * Internal consistency alone is not enough, and that is the whole point.
     * An administrator who corrects a digest, withdraws an artifact or
     * re-approves a re-tagged release changes what is approved without
     * changing the version; a cache entry that still agrees with its own
     * manifest would otherwise go on being served as though nothing had
     * happened. Such an entry is a miss, so the next fetch obtains and
     * verifies the approved artifact.
     *
     * @throws OpenCodeException
     */
    public function cached(DistributionTarget $target): ?CachedArtifact
    {
        $release = $this->release();

        return $this->cachedIn(
            $this->directory($release->version, $target),
            $release->artifactFor($target),
        );
    }

    /** Where one target's cache entry lives on the Factory host. */
    public function directory(string $version, DistributionTarget $target): string
    {
        return $this->root().DIRECTORY_SEPARATOR.$version.DIRECTORY_SEPARATOR.$target->name();
    }

    /** The configured cache root, as an absolute path, unverified. */
    public function root(): string
    {
        return rtrim((string) config('factory.opencode.cache'), DIRECTORY_SEPARATOR);
    }

    /*
    |--------------------------------------------------------------------------
    | Obtaining one artifact
    |--------------------------------------------------------------------------
    */

    /**
     * Download, verify, extract and publish one approved artifact.
     *
     * @throws OpenCodeException
     */
    private function acquire(ReleaseArtifact $artifact, string $directory): CachedArtifact
    {
        $this->requireSpace($directory);

        $archive = $directory.DIRECTORY_SEPARATOR.'.'.$artifact->asset.'.part';
        $staged = $directory.DIRECTORY_SEPARATOR.'.'.self::EXECUTABLE.'.incoming';

        try {
            $this->download($artifact, $archive);

            $digest = @hash_file('sha256', $archive);

            if ($digest === false) {
                throw OpenCodeException::downloadFailed($artifact->asset, 'the downloaded file could not be read back');
            }

            if (! hash_equals($artifact->sha256, $digest)) {
                throw OpenCodeException::archiveDigestMismatch($artifact->asset, $artifact->sha256, $digest);
            }

            $extracted = SafeArchive::extract(
                $archive,
                (string) config('factory.opencode.executable', self::EXECUTABLE),
                $staged,
                $artifact->asset,
            );

            $cached = new CachedArtifact(
                version: $artifact->version,
                target: $artifact->target,
                asset: $artifact->asset,
                archiveSha256: $artifact->sha256,
                executableSha256: $extracted['sha256'],
                path: $directory.DIRECTORY_SEPARATOR.self::EXECUTABLE,
                bytes: $extracted['bytes'],
                acquiredAt: now()->toIso8601String(),
            );

            $this->publish($staged, $cached, $directory);

            return $cached;
        } finally {
            // The archive is never kept: it is 128 MB of evidence for a
            // question already answered, and the executable's own digest is
            // what every later verification uses.
            @unlink($archive);
            @unlink($staged);
        }
    }

    /**
     * Fetch the approved artifact to a temporary path inside the cache.
     *
     * Streamed to disk rather than held in memory — a 128 MB response body is
     * not something to buffer — and bounded by the configured download timeout
     * so an unreachable or stalled location fails rather than hanging a worker.
     *
     * @throws OpenCodeException
     */
    private function download(ReleaseArtifact $artifact, string $destination): void
    {
        @unlink($destination);

        try {
            $response = Http::withOptions(['allow_redirects' => ['max' => 5, 'protocols' => ['https'], 'strict' => true]])
                ->withHeaders(['Accept' => 'application/octet-stream'])
                ->timeout($this->downloadTimeout())
                ->sink($destination)
                ->get($artifact->url);
        } catch (ConnectionException) {
            throw OpenCodeException::downloadFailed(
                $artifact->asset,
                'the distribution source could not be reached, or the transfer did not finish within '
                    .$this->downloadTimeout().' seconds'
            );
        } catch (Throwable) {
            throw OpenCodeException::downloadFailed($artifact->asset, 'the transfer failed');
        }

        if (! $response->successful()) {
            throw OpenCodeException::downloadFailed($artifact->asset, sprintf(
                'the distribution source answered with HTTP %d',
                $response->status(),
            ));
        }

        if (! is_file($destination) || filesize($destination) === 0) {
            throw OpenCodeException::downloadFailed($artifact->asset, 'nothing was written to the cache');
        }
    }

    /**
     * Put the verified executable and its manifest into the cache atomically.
     *
     * The manifest is written first and the executable renamed into place
     * second, so a reader never finds an executable the manifest cannot
     * describe. Both renames are within one directory, which is what makes
     * them atomic.
     *
     * @throws OpenCodeException
     */
    private function publish(string $staged, CachedArtifact $cached, string $directory): void
    {
        @chmod($staged, 0o755);

        $manifest = $directory.DIRECTORY_SEPARATOR.self::MANIFEST;
        $stagedManifest = $manifest.'.incoming';

        $written = @file_put_contents($stagedManifest, (string) json_encode(
            $cached->toArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
        ));

        if ($written === false || ! @rename($stagedManifest, $manifest)) {
            @unlink($stagedManifest);

            throw OpenCodeException::cacheNotUsable(sprintf('its manifest could not be written in [%s]', $directory));
        }

        if (! @rename($staged, $cached->path)) {
            throw OpenCodeException::cacheNotUsable(sprintf('the verified executable could not be published into [%s]', $directory));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The cache itself
    |--------------------------------------------------------------------------
    */

    /**
     * One cache entry, reconciled against its own manifest *and* against the
     * approved release artifact.
     *
     * @throws OpenCodeException
     */
    private function cachedIn(string $directory, ReleaseArtifact $approved): ?CachedArtifact
    {
        $executable = $directory.DIRECTORY_SEPARATOR.self::EXECUTABLE;
        $manifestPath = $directory.DIRECTORY_SEPARATOR.self::MANIFEST;

        if (! is_file($executable) || ! is_file($manifestPath)) {
            return null;
        }

        $manifest = json_decode((string) @file_get_contents($manifestPath), true);

        if (! is_array($manifest)) {
            return null;
        }

        $cached = CachedArtifact::fromArray($manifest, $executable);

        if ($cached === null) {
            return null;
        }

        // What the entry says it is, against what is approved now.
        if ($cached->version !== $approved->version
            || ! $cached->target->is($approved->target)
            || $cached->asset !== $approved->asset
            || ! hash_equals($approved->sha256, $cached->archiveSha256)) {
            return null;
        }

        // And what it actually is.
        $digest = @hash_file('sha256', $executable);

        if ($digest === false || ! hash_equals($cached->executableSha256, $digest)) {
            return null;
        }

        return $cached;
    }

    /**
     * Make sure one target's cache directory exists and can be written to.
     *
     * Unlike the workspace root, the artifact cache is the Factory's own: it
     * lives under the application's storage path and is created here. What is
     * not repaired is a path that exists and is the wrong thing.
     *
     * @throws OpenCodeException
     */
    private function prepareDirectory(string $version, DistributionTarget $target): string
    {
        $root = $this->root();

        if (! str_starts_with($root, DIRECTORY_SEPARATOR)) {
            throw OpenCodeException::cacheNotUsable(sprintf('[%s] is not an absolute path', $root));
        }

        $directory = $this->directory($version, $target);

        if (! is_dir($directory) && ! @mkdir($directory, 0o700, true) && ! is_dir($directory)) {
            throw OpenCodeException::cacheNotUsable(sprintf('[%s] could not be created', $directory));
        }

        if (! is_writable($directory)) {
            throw OpenCodeException::cacheNotUsable(sprintf('[%s] is not writable by this identity', $directory));
        }

        return $directory;
    }

    /** @throws OpenCodeException */
    private function requireSpace(string $directory): void
    {
        $free = @disk_free_space($directory);

        if ($free !== false && $free < self::REQUIRED_BYTES) {
            throw OpenCodeException::insufficientSpace($directory, self::REQUIRED_BYTES, (float) $free);
        }
    }

    /**
     * Hold one target's cache entry while it is being populated.
     *
     * An exclusive advisory lock on one file beside the entry: two workers
     * asking for the same artifact at the same time produce one download, and
     * the second finds the published artifact when it gets the lock. Blocking
     * is bounded, because waiting forever behind a dead process is worse than
     * failing clearly.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws OpenCodeException
     */
    private function withLock(string $directory, string $version, DistributionTarget $target, callable $callback): mixed
    {
        $handle = @fopen($directory.DIRECTORY_SEPARATOR.'.lock', 'c');

        if ($handle === false) {
            throw OpenCodeException::cacheNotUsable(sprintf('a lock file could not be created in [%s]', $directory));
        }

        $deadline = microtime(true) + $this->downloadTimeout();

        try {
            while (! flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw OpenCodeException::cacheBusy($version, $target->name());
                }

                usleep(200000);
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function downloadTimeout(): int
    {
        return (int) config('factory.opencode.download_timeout');
    }
}
