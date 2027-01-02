<?php

namespace App\Execution;

use App\OpenCode\Publication;
use App\Workspaces\Workspace;

/**
 * What GitHub holds, against the commit that was accepted.
 *
 * {@see Publication} says what changed on GitHub while an invocation ran. This
 * says whether what is there now is what was accepted, which a publication that
 * was verified may well not be. It rests on the same answer and asks nothing
 * again: that answer was given after the agent's server had been stopped.
 */
final readonly class RemoteDelivery
{
    /** The branch and an open pull request are both at the accepted commit. */
    public const AS_ACCEPTED = 'as_accepted';

    /** Something is missing, and nothing that is there is wrong. */
    public const INCOMPLETE = 'incomplete';

    /** GitHub holds something other than what was accepted or authorised. */
    public const INCORRECT = 'incorrect';

    /** GitHub could not be asked. */
    public const NOT_VERIFIED = 'not_verified';

    private const MISSING = ['branch_not_published', 'pull_request_missing'];

    /** @param  array<int, string>  $problems  Stable slugs; empty when there are none or GitHub was not asked. */
    private function __construct(
        public string $state,
        public array $problems,
        private Publication $publication,
    ) {}

    public static function of(Publication $publication, Workspace $workspace, Candidate $accepted): self
    {
        if ($publication->after === null) {
            return new self(self::NOT_VERIFIED, [], $publication);
        }

        $grant = $publication->grant;
        $commit = $publication->after->commit;
        $pullRequest = $publication->after->pullRequest;

        $problems = array_keys(array_filter([
            'another_repository' => $grant->repositoryId !== $workspace->repositoryId,
            'another_branch' => $grant->branch !== $accepted->expectedBranch,
            'branch_not_published' => $commit === null,
            'branch_at_another_commit' => $commit !== null && $commit !== $accepted->commit,
            'pull_request_missing' => $pullRequest === null,
            'pull_request_not_open' => $pullRequest !== null && $pullRequest->state !== 'open',
            'pull_request_at_another_commit' => $pullRequest !== null && $pullRequest->commit !== $accepted->commit,
            'pull_request_to_another_branch' => $pullRequest !== null && $pullRequest->base !== $grant->base,
        ]));

        return new self(match (true) {
            $problems === [] => self::AS_ACCEPTED,
            array_diff($problems, self::MISSING) === [] => self::INCOMPLETE,
            default => self::INCORRECT,
        }, $problems, $publication);
    }

    /** Whether the remote branch is at that commit, or null when GitHub did not say. */
    public function holds(Candidate $accepted): ?bool
    {
        return $this->publication->after === null ? null : $this->publication->after->commit === $accepted->commit;
    }

    /**
     * What may be served. The base is a name somebody else may have chosen, so
     * that it is the wrong one is said and the name is not.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $pullRequest = $this->publication->after?->pullRequest;

        return ['remote_state' => $this->state, 'problems' => $this->problems] + ($this->state === self::NOT_VERIFIED ? [] : [
            'branch' => $this->publication->grant->branch,
            'commit' => $this->publication->after?->commit,
            'pull_request' => $pullRequest === null ? null : [
                'number' => $pullRequest->number,
                'url' => $pullRequest->url,
                'state' => $pullRequest->state,
                'commit' => $pullRequest->commit,
            ],
        ]);
    }
}
