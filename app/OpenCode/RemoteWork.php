<?php

namespace App\OpenCode;

use App\GitHub\PullRequest;

/** What GitHub holds for one Factory branch at one moment. */
final readonly class RemoteWork
{
    public function __construct(
        /** The commit the branch points at, or null when there is no such branch. */
        public ?string $commit = null,
        public ?PullRequest $pullRequest = null,
    ) {}
}
