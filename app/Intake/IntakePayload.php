<?php

namespace App\Intake;

use App\Workspaces\GitReference;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * A validated intake envelope.
 *
 * This is the single transport contract shared by every entry point: the HTTP
 * endpoint and the queued job both build the envelope through
 * {@see self::fromArray()}, so an envelope accepted by one is accepted by the
 * other and persisted identically.
 *
 * Contract:
 *   repository_id string  required; the internal ID of a registered repository
 *   ref           string  optional; a branch name, tag name or full commit ID
 *   request       string  required, must contain at least one non-whitespace char
 *   context       array   optional; any JSON object or array, nested to any
 *                         depth; unknown fields are preserved verbatim
 *   external_id   string  optional; caller-supplied submission ID
 *
 * Targeting is explicit and structural. The repository is named by its
 * registry ID, never inferred from the natural-language request or from a
 * context field, and the envelope has no room for a repository URL, a
 * credential, a development environment definition or anything else that
 * would amount to registering a repository through intake: those are
 * administrative operations with their own commands.
 *
 * Both fields are validated here only for *syntax*. Whether the repository
 * exists, is enabled and has been verified is an admission question answered
 * from the registry by {@see RequestIntake}; whether the reference exists in
 * the remote is a question for workspace preparation, which is a later
 * milestone and is not asked at intake at all.
 *
 * Unknown top-level fields are rejected. Unknown *context* fields are kept —
 * the Factory does not claim to know every field a caller may need to pass:
 * context is where specifications, error logs, architecture notes, code
 * excerpts and schemas travel, and it has no schema of its own.
 *
 * Context is validated as an array, which in JSON terms accepts an object and
 * equally a top-level array. That is deliberate: both are structured data a
 * caller may reasonably send, and rejecting one would mean writing a schema
 * for context purely to enforce a distinction the Factory does not act on. A
 * scalar is rejected, because a bare string or number carries no structure to
 * preserve and `request` is where prose belongs.
 *
 * Capacity. Two independent limits apply. The natural-language `request` is
 * capped at {@see self::MAX_REQUEST_LENGTH} characters, because it is meant to
 * state one objective rather than carry the material. The submission as a whole
 * is capped by "factory.intake.max_payload_bytes", measured in bytes on the
 * encoded envelope so that both entry points reject exactly the same
 * submissions. An oversized envelope is rejected outright and never recorded:
 * nothing here truncates, summarises or splits what a caller sent.
 */
class IntakePayload
{
    public const MAX_REQUEST_LENGTH = 20000;

    public const MAX_EXTERNAL_ID_LENGTH = 191;

    private function __construct(
        public readonly string $repositoryId,
        public readonly ?string $ref,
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

        $unknown = array_diff(
            array_keys($envelope),
            ['repository_id', 'ref', 'request', 'context', 'external_id'],
        );

        if ($unknown !== []) {
            throw MalformedEnvelopeException::forField('envelope', [
                'Unknown envelope field(s): '.implode(', ', $unknown).'.',
            ]);
        }

        self::assertWithinPayloadLimit($envelope);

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
                'repository_id' => ['required', 'string', 'ulid'],
                'ref' => ['nullable', 'string', 'max:'.GitReference::MAX_LENGTH],
                'request' => ['required', 'string', 'max:'.self::MAX_REQUEST_LENGTH],
                'context' => ['nullable', 'array'],
                'external_id' => ['nullable', 'string', 'max:'.self::MAX_EXTERNAL_ID_LENGTH],
            ])->validate();
        } catch (ValidationException $exception) {
            throw MalformedEnvelopeException::fromValidation($exception);
        }

        $ref = $validated['ref'] ?? null;

        // An explicitly supplied reference is accepted or refused on its own
        // terms. There is no falling back to the repository's default branch
        // for a reference that was asked for and cannot be used.
        if ($ref !== null && ! GitReference::isValid($ref)) {
            throw MalformedEnvelopeException::forField('ref', [
                sprintf('The reference [%s] is not a usable branch name, tag name or full commit ID. ', $ref)
                    .GitReference::REQUIREMENT,
            ]);
        }

        return new self(
            repositoryId: $validated['repository_id'],
            ref: $ref,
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
            'repository_id' => $this->repositoryId,
            'ref' => $this->ref,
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
     *
     * It covers the submitted target — the repository ID and the reference as
     * the caller wrote it — because a submission identity reused against
     * another repository or another branch is a different submission. It
     * covers only what the caller submitted: the effective reference derived
     * from the repository's registered default branch is deliberately not
     * hashed, so that an administrator changing that default branch cannot
     * turn an otherwise identical repeat submission into a conflict.
     *
     * Encoding failures throw rather than degrade. json_encode() returns false
     * on data it cannot represent — a NAN, a resource, invalid UTF-8 — and
     * casting that to a string would hash the empty string, giving every such
     * submission the same hash and making unrelated requests look like repeats
     * of one another. An envelope that cannot be encoded is rejected at intake,
     * so this can only be reached by a caller building a payload by hand.
     *
     * @throws JsonException when the payload cannot be encoded as JSON.
     */
    public static function hashOf(array $payload): string
    {
        return hash('sha256', self::encode(self::canonicalise($payload)));
    }

    /**
     * @throws JsonException
     */
    private static function encode(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Reject a submission that cannot be encoded, or that is larger than the
     * configured limit.
     *
     * Size is measured on the encoded envelope in bytes, not on any single
     * field and not in characters: a limit in characters would let a multibyte
     * submission occupy several times the storage an ASCII one does.
     *
     * @throws MalformedEnvelopeException
     */
    private static function assertWithinPayloadLimit(array $envelope): void
    {
        try {
            $bytes = strlen(self::encode($envelope));
        } catch (JsonException $exception) {
            throw MalformedEnvelopeException::forField('envelope', [
                'The intake envelope must be encodable as JSON: '.$exception->getMessage().'.',
            ]);
        }

        $limit = (int) config('factory.intake.max_payload_bytes');

        if ($bytes > $limit) {
            throw MalformedEnvelopeException::forField('envelope', [
                sprintf(
                    'The intake envelope is %s bytes, which exceeds the maximum of %s bytes. '
                    .'Reduce the submitted context, or raise FACTORY_INTAKE_MAX_PAYLOAD_BYTES.',
                    number_format($bytes),
                    number_format($limit),
                ),
            ]);
        }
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
