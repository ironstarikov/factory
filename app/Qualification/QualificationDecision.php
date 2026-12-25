<?php

namespace App\Qualification;

use App\Enums\QualificationStrategy;

/**
 * A qualification decision the application has accepted as valid.
 *
 * The AI response is advisory. Nothing becomes a decision until it has passed
 * through {@see self::fromStructuredResponse()}, so a strategy recorded on a
 * request is always a strategy the Factory actually supports.
 */
final class QualificationDecision
{
    public const MAX_REASON_LENGTH = 2000;

    private function __construct(
        public readonly bool $accepted,
        public readonly ?QualificationStrategy $strategy,
        public readonly string $reason,
    ) {}

    /**
     * Validate a structured agent response against the business rules.
     *
     * Fields the application did not ask for are ignored rather than rejected;
     * everything the contract does define is enforced.
     *
     * @param  array<string, mixed>  $response
     *
     * @throws InvalidQualificationResponseException
     */
    public static function fromStructuredResponse(array $response): self
    {
        foreach (['accepted', 'strategy', 'reason'] as $field) {
            if (! array_key_exists($field, $response)) {
                throw InvalidQualificationResponseException::because("the [{$field}] field is missing.");
            }
        }

        if (! is_bool($response['accepted'])) {
            throw InvalidQualificationResponseException::because('the [accepted] field is not a boolean.');
        }

        if (! is_string($response['reason']) || trim($response['reason']) === '') {
            throw InvalidQualificationResponseException::because('the [reason] field is empty.');
        }

        $strategy = self::resolveStrategy($response['strategy']);

        if ($response['accepted'] && $strategy === null) {
            throw InvalidQualificationResponseException::because('the request was accepted without a strategy.');
        }

        if (! $response['accepted'] && $strategy !== null) {
            throw InvalidQualificationResponseException::because(
                sprintf('the request was denied but carried the strategy [%s].', $strategy->value),
            );
        }

        return new self(
            accepted: $response['accepted'],
            strategy: $strategy,
            reason: mb_substr(trim($response['reason']), 0, self::MAX_REASON_LENGTH),
        );
    }

    /**
     * @throws InvalidQualificationResponseException
     */
    private static function resolveStrategy(mixed $strategy): ?QualificationStrategy
    {
        if ($strategy === null) {
            return null;
        }

        if ($strategy === '') {
            // Null is how the contract says "no strategy". An empty string is
            // not a second way of saying it: it is a response that named a
            // strategy field and failed to fill it, which the Factory cannot
            // interpret on the model's behalf.
            throw InvalidQualificationResponseException::because(
                'the [strategy] field is an empty string, which is not a strategy identifier.',
            );
        }

        if (! is_string($strategy)) {
            throw InvalidQualificationResponseException::because('the [strategy] field is not a strategy identifier.');
        }

        return QualificationStrategy::tryFrom($strategy)
            ?? throw InvalidQualificationResponseException::because(
                sprintf('the strategy [%s] is not supported.', $strategy),
            );
    }

    /** The decision as it is persisted on the factory request. */
    public function toArray(): array
    {
        return [
            'accepted' => $this->accepted,
            'strategy' => $this->strategy?->value,
            'reason' => $this->reason,
        ];
    }
}
