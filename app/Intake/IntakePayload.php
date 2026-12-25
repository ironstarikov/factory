<?php

namespace App\Intake;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A validated intake envelope.
 *
 * This is the single transport contract shared by every entry point: the HTTP
 * endpoint and the queued job both build the envelope through
 * {@see self::fromArray()}, so an envelope accepted by one is accepted by the
 * other and persisted identically.
 *
 * Contract:
 *   request     string  required, must contain at least one non-whitespace char
 *   context     object  optional; unknown fields are preserved verbatim
 *   external_id string  optional; caller-supplied submission ID
 *
 * Unknown top-level fields are rejected. Unknown *context* fields are kept —
 * the Factory does not claim to know every field a caller may need to pass.
 */
class IntakePayload
{
    public const MAX_REQUEST_LENGTH = 20000;

    public const MAX_EXTERNAL_ID_LENGTH = 191;

    private function __construct(
        public readonly string $request,
        public readonly ?array $context,
        public readonly ?string $externalId,
    ) {}

    /**
     * @throws MalformedEnvelopeException
     */
    public static function fromArray(mixed $envelope): self
    {
        if (! is_array($envelope) || array_is_list($envelope)) {
            throw MalformedEnvelopeException::forField('envelope', [
                'The intake envelope must be a JSON object.',
            ]);
        }

        $unknown = array_diff(array_keys($envelope), ['request', 'context', 'external_id']);

        if ($unknown !== []) {
            throw MalformedEnvelopeException::forField('envelope', [
                'Unknown envelope field(s): '.implode(', ', $unknown).'.',
            ]);
        }

        // Laravel skips non-implicit rules for blank strings, so a
        // whitespace-only submission ID has to be rejected explicitly.
        if (isset($envelope['external_id']) && is_string($envelope['external_id'])
            && trim($envelope['external_id']) === '') {
            throw MalformedEnvelopeException::forField('external_id', [
                'The external id field must not be blank.',
            ]);
        }

        try {
            $validated = Validator::make($envelope, [
                'request' => ['required', 'string', 'max:'.self::MAX_REQUEST_LENGTH],
                'context' => ['nullable', 'array'],
                'external_id' => ['nullable', 'string', 'max:'.self::MAX_EXTERNAL_ID_LENGTH],
            ])->validate();
        } catch (ValidationException $exception) {
            throw MalformedEnvelopeException::fromValidation($exception);
        }

        return new self(
            request: $validated['request'],
            context: $validated['context'] ?? null,
            externalId: isset($validated['external_id']) ? trim($validated['external_id']) : null,
        );
    }

    /**
     * The original submission, exactly as it will be stored. Never rewritten.
     */
    public function originalPayload(): array
    {
        return array_filter([
            'request' => $this->request,
            'context' => $this->context,
        ], static fn ($value) => $value !== null);
    }

    public function hash(): string
    {
        return self::hashOf($this->originalPayload());
    }

    /**
     * A canonical content hash: key order in the submitted context must not
     * make an otherwise identical resubmission look like a conflict.
     */
    public static function hashOf(array $payload): string
    {
        return hash('sha256', (string) json_encode(
            self::canonicalise($payload),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    private static function canonicalise(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(static fn ($item) => self::canonicalise($item), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
