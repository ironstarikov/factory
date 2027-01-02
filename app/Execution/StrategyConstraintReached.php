<?php

namespace App\Execution;

use RuntimeException;

/**
 * An engineering invocation this strategy execution was not permitted to begin.
 *
 * Nothing was recorded, started or submitted. A strategy may catch it and
 * conclude with what it has. One that lets it escape is recorded as
 * unsuccessful for this reason, provided its engineering work has stopped.
 */
class StrategyConstraintReached extends RuntimeException
{
    public const DURATION = 'execution_allowance_exhausted';

    public const INVOCATIONS = 'invocation_limit_reached';

    public const EXPENDITURE = 'expenditure_threshold_reached';

    /** What was already spent is not known well enough to hold against the threshold. */
    public const EXPENDITURE_NOT_ESTABLISHED = 'expenditure_not_established';

    /** An earlier invocation of this execution is not accounted for. Not a resource, and never the end of one. */
    public const UNRESOLVED = 'engineering_unresolved';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
