<?php

namespace App\Intake;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The transport envelope could not be understood.
 *
 * This is a transport-level rejection, not a semantic denial: the request is
 * never recorded and never qualified. A request that is well-formed but
 * unsupported is recorded first and denied during qualification instead.
 */
class MalformedEnvelopeException extends RuntimeException
{
    /** @param array<string, array<int, string>> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The intake envelope is malformed: '.json_encode($errors));
    }

    public static function fromValidation(ValidationException $exception): self
    {
        return new self($exception->errors());
    }

    /** @param array<int, string> $messages */
    public static function forField(string $field, array $messages): self
    {
        return new self([$field => $messages]);
    }
}
