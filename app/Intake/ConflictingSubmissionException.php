<?php

namespace App\Intake;

use App\Models\FactoryRequest;
use RuntimeException;

/**
 * A submission reused an external ID with different content.
 *
 * The previously recorded request is left untouched; the conflicting payload
 * is not persisted and not qualified.
 */
class ConflictingSubmissionException extends RuntimeException
{
    public function __construct(public readonly FactoryRequest $existing)
    {
        parent::__construct(sprintf(
            'External submission ID [%s] was already recorded with different content.',
            (string) $existing->external_id,
        ));
    }
}
