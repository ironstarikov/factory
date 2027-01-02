<?php

namespace App\Execution;

/**
 * What Git said about a strategy's checkout at one moment.
 *
 * Observed by {@see CandidateInspection} and by nobody else. It says what is
 * there, and nothing about whether it is any good.
 */
final readonly class Candidate
{
    public function __construct(
        public string $expectedBranch,
        /** The commit the workspace was prepared at. */
        public string $source,
        /** The branch that is checked out, or null when none is. */
        public ?string $branch,
        public string $commit,
        public bool $descendsFromSource,
        /** How many commits it has that the source does not. */
        public int $commits,
        /** How many files differ between the two commits. */
        public int $filesChanged,
        /** How many changes are not committed, files Git was not told to ignore included. */
        public int $uncommitted,
        /** Identifies those changes by path and kind. Not by content. */
        public string $uncommittedDigest,
        /** How many files Git was told not to look at for changes. */
        public int $concealed,
    ) {}

    /** Whether nobody has done anything here yet. */
    public function isSource(): bool
    {
        return $this->branch === $this->expectedBranch && $this->commit === $this->source;
    }

    /**
     * Why this is not a candidate, as stable slugs; empty when it is one.
     *
     * Preparing an environment may itself leave files behind, so what was
     * there before the work is not held against it. Anything else is: what was
     * verified would not be what was committed.
     *
     * @return array<int, string>
     */
    public function problems(self $baseline): array
    {
        return array_keys(array_filter([
            'not_on_the_working_branch' => $this->branch !== $this->expectedBranch,
            'nothing_committed' => $this->commit === $this->source,
            'not_descended_from_the_source' => ! $this->descendsFromSource,
            'nothing_changed' => $this->commit !== $this->source && $this->filesChanged === 0,
            'uncommitted_changes' => $this->uncommitted > 0 && $this->uncommittedDigest !== $baseline->uncommittedDigest,
            'concealed_changes' => $this->concealed > $baseline->concealed,
        ]));
    }

    /** Whether this is the same checkout in the same state, as far as Git was asked. */
    public function matches(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /** @return array<string, bool|int|string|null> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
