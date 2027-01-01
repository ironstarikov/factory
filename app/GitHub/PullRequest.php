<?php

namespace App\GitHub;

/** One pull request, as GitHub itself reported it. */
final readonly class PullRequest
{
    public function __construct(
        public int $number,
        /** "open", "closed" or "merged". */
        public string $state,
        /** The branch it asks to be merged into. */
        public string $base,
        /** The commit GitHub has for its head. */
        public string $commit,
        public string $url,
    ) {}

    /**
     * Read one entry of a pull request list, or null when it is not a pull
     * request from that branch of that repository.
     *
     * The head is checked here because the list filter is a request: an
     * unrecognised filter is ignored and answers with somebody else's.
     */
    public static function from(mixed $entry, string $repository, string $branch): ?self
    {
        $number = data_get($entry, 'number');
        $commit = data_get($entry, 'head.sha');
        $base = data_get($entry, 'base.ref');
        $state = data_get($entry, 'state');

        if (! is_int($number) || $number < 1
            || data_get($entry, 'head.ref') !== $branch
            || data_get($entry, 'head.repo.full_name') !== $repository
            || ! is_string($commit) || preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1
            || ! is_string($base) || $base === '' || mb_strlen($base) > 255
            || ! in_array($state, ['open', 'closed'], true)) {
            return null;
        }

        return new self(
            number: $number,
            state: data_get($entry, 'merged_at') !== null ? 'merged' : $state,
            base: $base,
            commit: $commit,
            // Composed rather than copied: a URL somebody will follow.
            url: sprintf('https://github.com/%s/pull/%d', $repository, $number),
        );
    }

    /** @return array{number: int, state: string, base: string, commit: string, url: string} */
    public function toArray(): array
    {
        return [
            'number' => $this->number,
            'state' => $this->state,
            'base' => $this->base,
            'commit' => $this->commit,
            'url' => $this->url,
        ];
    }
}
