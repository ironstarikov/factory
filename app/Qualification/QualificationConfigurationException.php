<?php

namespace App\Qualification;

use RuntimeException;

/**
 * The AI configuration required for qualification is missing or incomplete.
 *
 * Retrying cannot fix this, so the request is failed immediately instead of
 * burning the retry budget against a provider that can never answer.
 */
class QualificationConfigurationException extends RuntimeException
{
    public static function unknownProvider(string $provider): self
    {
        return new self(sprintf('No AI provider named [%s] is configured.', $provider));
    }

    public static function missingCredentials(string $provider): self
    {
        return new self(sprintf('No API key is configured for AI provider [%s].', $provider));
    }
}
