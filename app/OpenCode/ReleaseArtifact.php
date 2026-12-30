<?php

namespace App\OpenCode;

/**
 * One approved release artifact: a version, a target, a file name, a digest
 * and the one location it may be obtained from.
 *
 * Every field comes from administrator-controlled configuration. Nothing here
 * is ever built from a Factory Request, a repository, a command argument or a
 * response body — which is the whole reason this object exists rather than a
 * URL being assembled where it is used.
 */
final readonly class ReleaseArtifact
{
    public function __construct(
        public string $version,
        public DistributionTarget $target,
        /** The release asset's file name, e.g. "opencode-linux-arm64.tar.gz". */
        public string $asset,
        /** The SHA-256 of the *archive*, as published in the release's SHA256SUMS. */
        public string $sha256,
        /** The approved location, already checked against the approved sources. */
        public string $url,
    ) {}
}
