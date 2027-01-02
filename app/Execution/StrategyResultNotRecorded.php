<?php

namespace App\Execution;

use RuntimeException;

/**
 * A strategy ended and its result could not be recorded, because the request no
 * longer belonged to the attempt that executed it.
 *
 * Reported rather than repaired, like {@see PreparationNotRecorded}: whatever
 * moved the request is not overwritten, and the workspace is left as it is. The
 * result travels with the exception so that it is not lost with it.
 */
class StrategyResultNotRecorded extends RuntimeException
{
    public function __construct(
        public readonly string $factoryRequestId,
        public readonly string $executionId,
        public readonly StrategyResult $result,
    ) {
        parent::__construct(sprintf(
            'Strategy execution [%s] ended [%s] and could not be recorded against factory request [%s], which it no '
                .'longer owns. Nothing was overwritten, and the workspace was left as it is.',
            $executionId,
            $result->outcome->value,
            $factoryRequestId,
        ));
    }
}
