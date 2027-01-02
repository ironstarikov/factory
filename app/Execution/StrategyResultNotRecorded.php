<?php

namespace App\Execution;

use RuntimeException;
use Throwable;

/**
 * A strategy ended and its result could not be recorded: the request no longer
 * belonged to the attempt that executed it, or the write itself failed.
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
        ?Throwable $previous = null,
    ) {
        parent::__construct(sprintf(
            'Strategy execution [%s] ended [%s] and could not be recorded against factory request [%s]%s. Nothing was '
                .'overwritten, and the workspace was left as it is.',
            $executionId,
            $result->outcome->value,
            $factoryRequestId,
            $previous === null ? ', which it no longer owns' : ', because the write failed',
        ), previous: $previous);
    }
}
