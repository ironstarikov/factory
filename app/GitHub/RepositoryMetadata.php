<?php

namespace App\GitHub;

/**
 * Authoritative repository metadata, exactly as GitHub reported it.
 *
 * Constructed only from a validated GitHub response, so anything downstream
 * may persist these four values without re-checking them.
 */
final readonly class RepositoryMetadata
{
    public function __construct(
        public int $id,
        public string $name,
        public string $cloneUrl,
        public string $defaultBranch,
    ) {}

    /**
     * Decode and validate one "gh api repos/{owner}/{repo}" response.
     *
     * A response that is not JSON, or that is missing any of the four fields
     * the registry depends on, is a failure rather than a record with holes in
     * it. The requested name is used for the message only; the name that is
     * kept is GitHub's own, which may differ after a rename.
     *
     * @throws GitHubException
     */
    public static function fromJson(string $json, string $requested): self
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw GitHubException::malformedMetadata($requested);
        }

        $id = $decoded['id'] ?? null;
        $name = $decoded['full_name'] ?? null;
        $cloneUrl = $decoded['clone_url'] ?? null;
        $branch = $decoded['default_branch'] ?? null;

        $valid = is_int($id) && $id > 0
            && is_string($name) && GitHub::isRepositoryName($name)
            && is_string($cloneUrl) && self::isHttpsUrl($cloneUrl)
            && is_string($branch) && $branch !== '' && mb_strlen($branch) <= 255;

        if (! $valid) {
            throw GitHubException::malformedMetadata($requested);
        }

        return new self($id, $name, $cloneUrl, $branch);
    }

    /** A clone URL must be an ordinary HTTPS URL carrying no credentials. */
    private static function isHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && filled($parts['host'] ?? null)
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && mb_strlen($url) <= 255;
    }
}
