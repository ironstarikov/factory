<?php

namespace App\OpenCode;

/**
 * What one authorised invocation published, as far as anybody can say.
 *
 * Two accounts that are never merged. `state`, `commit` and `pull_request` are
 * what GitHub answered when the Factory asked it. `reported` is how the agent's
 * own commands ended, which is a claim: a command that exited successfully may
 * have published nothing, and one that failed may have published everything.
 *
 * It is not an outcome of the work. An invocation that published nothing may be
 * entirely successful.
 */
final readonly class Publication
{
    /** GitHub holds something for this branch that it did not hold before. */
    public const VERIFIED = 'verified';

    /** GitHub answered, and nothing had changed. */
    public const NOTHING = 'nothing_published';

    /** GitHub could not be asked, so neither of the above is known. */
    public const UNVERIFIED = 'not_verified';

    public const REPORTED_SUCCEEDED = 'succeeded';

    public const REPORTED_FAILED = 'failed';

    public const NOT_ATTEMPTED = 'not_attempted';

    /** The evidence that would say was not read in full. */
    public const UNKNOWN = 'unknown';

    /** The credential was found in the container after the server stopped. */
    public const RESIDUE_FOUND = 'found';

    /** Every place that is searched was read in full, and it was in none of them. Not proof that it is nowhere. */
    public const RESIDUE_NONE_FOUND = 'none_found';

    /** The search was incomplete or could not be made, so neither of the above is known. */
    public const RESIDUE_UNKNOWN = 'not_established';

    /**
     * @param  array{push: string, pull_request: string}  $reported
     * @param  array{state: string, found: array<int, string>, unsearched: array<int, string>, because: string|null}  $residue
     */
    public function __construct(
        public PublishingGrant $grant,
        public ?RemoteWork $after,
        public array $reported,
        public array $residue,
        /** Why GitHub could not be asked, when it could not. */
        public ?string $because = null,
    ) {}

    public function state(): string
    {
        return match (true) {
            $this->after === null => self::UNVERIFIED,
            $this->pushed() || $this->openedPullRequest() => self::VERIFIED,
            default => self::NOTHING,
        };
    }

    /** Whether the branch moved while this invocation ran. */
    public function pushed(): bool
    {
        return $this->after?->commit !== null && $this->after->commit !== $this->grant->before->commit;
    }

    /** Whether a pull request appeared while this invocation ran. */
    public function openedPullRequest(): bool
    {
        return $this->after?->pullRequest !== null
            && $this->after->pullRequest->number !== $this->grant->before->pullRequest?->number;
    }

    /** Whether the credential was found, or may have been left where nobody looked. */
    public function credentialUnaccountedFor(): bool
    {
        return $this->residue['state'] !== self::RESIDUE_NONE_FOUND;
    }

    /** What the search for the credential established, and no more than that. */
    public function credentialSummary(): string
    {
        return match ($this->residue['state']) {
            self::RESIDUE_FOUND => sprintf(
                'FOUND in: %s%s',
                str_replace('_', ' ', implode(', ', $this->residue['found'])),
                $this->residue['because'] === null ? '' : ' ('.$this->residue['because'].')',
            ),
            self::RESIDUE_NONE_FOUND => 'none detected in the places searched, which is not proof that there is none',
            default => sprintf('not established: %s', (string) $this->residue['because']),
        };
    }

    public function summary(): string
    {
        $pullRequest = $this->after?->pullRequest;

        return match ($this->state()) {
            self::VERIFIED => sprintf(
                'GitHub holds %s at %s%s',
                $this->grant->branch,
                $this->after?->commit === null ? 'no commit' : substr($this->after->commit, 0, 12),
                $pullRequest === null ? ', with no pull request' : sprintf(', pull request %s (%s)', $pullRequest->url, $pullRequest->state),
            ),
            self::NOTHING => 'GitHub was asked, and nothing was published',
            default => sprintf('what was published is not verified: %s', (string) $this->because),
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'state' => $this->state(),
            'because' => $this->because,
        ] + $this->grant->describe() + [
            'commit' => $this->after?->commit,
            'commit_before' => $this->grant->before->commit,
            'pushed' => $this->after === null ? null : $this->pushed(),
            'pull_request' => $this->after?->pullRequest?->toArray(),
            'opened_pull_request' => $this->after === null ? null : $this->openedPullRequest(),
            'reported' => $this->reported,
            'credential_residue' => $this->residue,
        ];
    }
}
