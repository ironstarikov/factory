<?php

namespace App\GitHub;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * The Factory's one way of asking GitHub a question.
 *
 * It wraps a single subprocess — "gh api repos/{owner}/{repo}" — because that
 * is the only external call this milestone needs. It is deliberately not an
 * API client, an SDK or a provider interface: GitHub is the only supported
 * repository host, and a second question can be added as a second method.
 *
 * Three rules shape it, and all three are about the credential:
 *
 * - The token is supplied per call and reaches the subprocess through its own
 *   environment. It is never written to a Git config, embedded in a URL, or
 *   passed as an argument, where "ps" would show it. Two concurrent calls for
 *   two repositories are therefore independent.
 * - Nothing global is consulted or changed. GH_TOKEN takes precedence over the
 *   CLI's stored session, so an invalid token fails rather than quietly
 *   falling back to whichever identity happens to be logged in on the host.
 * - No subprocess output is ever forwarded. Failures are classified by how the
 *   command failed, and the sentence an administrator reads is written here.
 */
class GitHub
{
    /**
     * Retrieve authoritative metadata for one repository.
     *
     * @param  string  $repository  An "owner/repository" name.
     * @param  string  $token  The GitHub PAT to authenticate this one call.
     *
     * @throws GitHubException
     */
    public function repository(string $repository, string $token): RepositoryMetadata
    {
        if (! self::isRepositoryName($repository)) {
            throw GitHubException::invalidRepositoryName();
        }

        if (trim($token) === '') {
            throw GitHubException::missingCredentials();
        }

        try {
            $result = Process::env($this->environment($token))
                ->timeout($this->timeout())
                // An argument list, not a command string: nothing here reaches
                // a shell, so no repository name can become an argument of its
                // own however it is spelled.
                ->run(['gh', 'api', '-H', 'Accept: application/vnd.github+json', 'repos/'.$repository]);
        } catch (ProcessTimedOutException) {
            throw GitHubException::timedOut($this->timeout());
        } catch (Throwable) {
            throw GitHubException::cliMissing();
        }

        if (! $result->successful()) {
            throw $this->explain($repository, $result->output().$result->errorOutput(), $result->exitCode());
        }

        return RepositoryMetadata::fromJson($result->output(), $repository);
    }

    /**
     * Confirm that a credential may read a repository's pull requests.
     *
     * Verification asks this because the Factory's eventual output is a pull
     * request, and a credential that cannot so much as list them will not be
     * able to open one. One page of one item is requested: the question is
     * whether the collection can be read at all, not what is in it.
     *
     * **An empty collection is a success.** A repository with no open or
     * closed pull requests is perfectly ordinary, and reading zero of them is
     * proof of read access all the same.
     *
     * It establishes *read* access and nothing else. Creating, updating and
     * merging pull requests are separate GitHub permissions, they are not
     * exercised here — verification never creates a pull request — and they
     * cannot be inferred from this call or from a successful branch push.
     *
     * @param  string  $repository  An "owner/repository" name.
     * @param  string  $token  The GitHub PAT to authenticate this one call.
     * @return int How many pull requests the first page carried: 0 or 1.
     *
     * @throws GitHubException
     */
    public function pullRequests(string $repository, string $token): int
    {
        if (! self::isRepositoryName($repository)) {
            throw GitHubException::invalidRepositoryName();
        }

        if (trim($token) === '') {
            throw GitHubException::missingCredentials();
        }

        try {
            $result = Process::env($this->environment($token))
                ->timeout($this->timeout())
                ->run([
                    'gh', 'api', '-H', 'Accept: application/vnd.github+json',
                    'repos/'.$repository.'/pulls?state=all&per_page=1',
                ]);
        } catch (ProcessTimedOutException) {
            throw GitHubException::timedOut($this->timeout());
        } catch (Throwable) {
            throw GitHubException::cliMissing();
        }

        if (! $result->successful()) {
            throw $this->explain($repository, $result->output().$result->errorOutput(), $result->exitCode(), 'Pull requests: Read');
        }

        $decoded = json_decode($result->output(), true);

        // A list, possibly empty. Anything else — an object, a string, a
        // fragment of HTML from a proxy — is not a pull request collection,
        // and read access has not been established by receiving it.
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw GitHubException::malformedPullRequests($repository);
        }

        return count($decoded);
    }

    /**
     * The commit one branch points at, or null when there is no such branch.
     *
     * Asked of the API rather than of Git, so that no checkout and none of its
     * configuration has any part in the answer. The route lists the references
     * beginning with a name, which is how a branch that does not exist is told
     * apart from a repository that cannot be read.
     *
     * @throws GitHubException
     */
    public function branchCommit(string $repository, string $branch, string $token): ?string
    {
        $references = $this->list(
            $repository,
            'git/matching-refs/heads/'.implode('/', array_map(rawurlencode(...), explode('/', $branch))),
            $token,
            'Contents: Read',
        );

        foreach ($references as $reference) {
            if (data_get($reference, 'ref') !== 'refs/heads/'.$branch) {
                continue;
            }

            $commit = data_get($reference, 'object.sha');

            if (! is_string($commit) || preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1) {
                throw GitHubException::unreadableAnswer($repository);
            }

            return $commit;
        }

        return null;
    }

    /**
     * The newest pull request from one branch of a repository, preferring an
     * open one, or null when there is none.
     *
     * @throws GitHubException
     */
    public function pullRequestFrom(string $repository, string $branch, string $token): ?PullRequest
    {
        $pullRequests = array_filter(array_map(
            fn (mixed $entry): ?PullRequest => PullRequest::from($entry, $repository, $branch),
            $this->list($repository, 'pulls?'.http_build_query([
                'state' => 'all',
                'head' => explode('/', $repository)[0].':'.$branch,
                'sort' => 'created',
                'direction' => 'desc',
                'per_page' => 100,
            ]), $token, 'Pull requests: Read'),
        ));

        return array_find($pullRequests, fn (PullRequest $pullRequest): bool => $pullRequest->state === 'open')
            ?? array_first($pullRequests);
    }

    /**
     * One authenticated read of a list belonging to a repository.
     *
     * @return array<int, mixed>
     *
     * @throws GitHubException
     */
    private function list(string $repository, string $path, string $token, string $permission): array
    {
        if (! self::isRepositoryName($repository)) {
            throw GitHubException::invalidRepositoryName();
        }

        if (trim($token) === '') {
            throw GitHubException::missingCredentials();
        }

        try {
            $result = Process::env($this->environment($token))
                ->timeout($this->timeout())
                ->run(['gh', 'api', '-H', 'Accept: application/vnd.github+json', 'repos/'.$repository.'/'.$path]);
        } catch (ProcessTimedOutException) {
            throw GitHubException::timedOut($this->timeout());
        } catch (Throwable) {
            throw GitHubException::cliMissing();
        }

        if (! $result->successful()) {
            throw $this->explain($repository, $result->output().$result->errorOutput(), $result->exitCode(), $permission);
        }

        $decoded = json_decode($result->output(), true);

        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw GitHubException::unreadableAnswer($repository);
        }

        return $decoded;
    }

    /**
     * Whether a string is a well-formed "owner/repository" name.
     *
     * Validation is not a security control here — arguments are passed as an
     * array — but an obviously wrong name should fail before an administrator
     * is asked to type a token for it.
     */
    public static function isRepositoryName(string $repository): bool
    {
        [, $name] = array_pad(explode('/', $repository, 2), 2, '');

        if ($name === '.' || $name === '..') {
            return false;
        }

        return preg_match(
            '#^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})/[A-Za-z0-9_.][A-Za-z0-9_.-]{0,99}$#',
            $repository,
        ) === 1;
    }

    /**
     * The canonical HTTPS clone URL for an "owner/repository" name.
     *
     * GitHub reports exactly this for every repository it hosts, so it is both
     * what registration stores and what the Factory will accept later. It
     * carries no credential, and nothing ever adds one to it.
     */
    public static function canonicalCloneUrl(string $repository): string
    {
        return 'https://github.com/'.$repository.'.git';
    }

    /**
     * Whether a clone URL is the canonical one for a given repository.
     *
     * An equality test, deliberately. Every way a clone URL could be wrong —
     * an unexpected host, an embedded credential, "ssh://" or "git://" instead
     * of HTTPS, a query string, a fragment, a path belonging to some other
     * repository — is a way it differs from the one URL GitHub itself reports,
     * and the Factory authenticates to whatever a clone URL names.
     */
    public static function isCanonicalCloneUrl(string $url, string $repository): bool
    {
        return self::isRepositoryName($repository)
            && $url === self::canonicalCloneUrl($repository);
    }

    /**
     * The environment one "gh" subprocess runs with.
     *
     * GH_TOKEN authenticates this call and nothing else. The prompt and
     * notifier switches keep a non-interactive command non-interactive: a CLI
     * that stops to ask an administrator to log in would hang a queue worker.
     *
     * @return array<string, string>
     */
    private function environment(string $token): array
    {
        return [
            'GH_TOKEN' => $token,
            'GH_PROMPT_DISABLED' => '1',
            'GH_NO_UPDATE_NOTIFIER' => '1',
            'NO_COLOR' => '1',
        ];
    }

    /**
     * Turn a failed "gh" invocation into a sentence written here.
     *
     * The output is read to classify the failure and is then discarded. It is
     * never shown, logged or attached to the exception: "gh" echoes the
     * request it made, and the token travelled with it.
     */
    private function explain(
        string $repository,
        string $output,
        ?int $exitCode,
        string $permission = 'Metadata: Read',
    ): GitHubException {
        // The HTTP status comes first, deliberately. A shell reports an
        // unknown command with "command not found", and GitHub reports an
        // unreachable repository as "Not Found": the two are not the same
        // diagnosis, and only one of them is about the host.
        return match (true) {
            preg_match('/HTTP 401|Bad credentials/i', $output) === 1 => GitHubException::invalidCredentials($repository),
            preg_match('/HTTP 403/i', $output) === 1 => GitHubException::forbidden($repository, $permission),
            preg_match('/HTTP 404/i', $output) === 1 => GitHubException::notFound($repository),
            $exitCode === 127 => GitHubException::cliMissing(),
            preg_match('/command not found|No such file or directory/i', $output) === 1 => GitHubException::cliMissing(),
            default => GitHubException::unavailable($repository),
        };
    }

    /** Seconds any single GitHub call may take. */
    private function timeout(): int
    {
        return (int) config('factory.repositories.timeout');
    }
}
