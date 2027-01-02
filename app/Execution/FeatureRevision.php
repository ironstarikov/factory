<?php

namespace App\Execution;

use App\OpenCode\InvocationOutcome;

/** One attempt at a feature, and the review of it, as far as they got. */
final class FeatureRevision
{
    public ?EngineeringReport $report = null;

    /** What the engineer left. */
    public ?Candidate $candidate = null;

    public ?InvocationOutcome $reviewed = null;

    public ?ReviewReport $review = null;

    /** What the reviewer left, which should be the same. */
    public ?Candidate $afterReview = null;

    public function __construct(
        /** "engineering" or "correction". */
        public readonly string $role,
        public readonly InvocationOutcome $engineered,
    ) {}
}
