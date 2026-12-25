<?php

namespace App\Qualification;

use Laravel\Ai\Exceptions\AiException;

/**
 * The qualification agent returned something the application cannot act on.
 *
 * This is a technical failure, never a denial: a malformed, contradictory or
 * unknown-strategy response says nothing about whether the request is
 * supported, so the job retries rather than recording a decision.
 */
class InvalidQualificationResponseException extends AiException
{
    public static function because(string $problem): self
    {
        return new self('The qualification agent returned an unusable decision: '.$problem);
    }
}
