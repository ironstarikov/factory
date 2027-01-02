<?php

namespace App\Execution;

use App\Enums\StrategyOutcome;
use RuntimeException;

/**
 * A strategy execution that was recorded and needs an operator to look at it.
 *
 * It exists to make the queue job fail, so that it is found where failed jobs
 * are. What happened is on the request. A strategy that concluded without
 * satisfying its objective is not one of these.
 */
class StrategyDidNotConclude extends RuntimeException
{
    public static function describes(StrategyResult $result): bool
    {
        return in_array($result->outcome, [StrategyOutcome::Failed, StrategyOutcome::Interrupted], true);
    }

    public function __construct(string $factoryRequestId, string $executionId, public readonly StrategyResult $result)
    {
        parent::__construct(sprintf(
            'Strategy execution [%s] of factory request [%s] ended [%s] (%s). The outcome is recorded on the request, '
                .'and nothing will be retried.',
            $executionId,
            $factoryRequestId,
            $result->outcome->value,
            $result->terminationReason,
        ));
    }
}
