<?php

namespace App\Enums;

/**
 * How one strategy execution ended, in the strategy's own judgement.
 *
 * A statement about the requested objective, and independent of how any single
 * engineering invocation ended: a strategy may complete after an invocation
 * failed, and may be unsuccessful although every invocation succeeded.
 */
enum StrategyOutcome: string
{
    /** The objective was established as satisfied and the required deliverables exist. */
    case Completed = 'completed';

    /** The strategy ran to its own conclusion without satisfying the objective. */
    case Unsuccessful = 'unsuccessful';

    /** An operational failure prevented the strategy from concluding. */
    case Failed = 'failed';

    /** Execution was interrupted, or what it did cannot be established. */
    case Interrupted = 'interrupted';

    /** The lifecycle status a request ends in when its strategy ends this way. */
    public function requestStatus(): FactoryRequestStatus
    {
        return match ($this) {
            self::Completed => FactoryRequestStatus::Completed,
            self::Unsuccessful => FactoryRequestStatus::Unsuccessful,
            self::Failed => FactoryRequestStatus::Failed,
            self::Interrupted => FactoryRequestStatus::Interrupted,
        };
    }
}
