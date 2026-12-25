<?php

namespace App\Intake;

use RuntimeException;

/** Guards the original submission against modification after intake. */
class ImmutablePayloadException extends RuntimeException
{
    public function __construct(public readonly string $attribute)
    {
        parent::__construct(sprintf(
            'The attribute [%s] of a recorded factory request is immutable.',
            $attribute,
        ));
    }
}
