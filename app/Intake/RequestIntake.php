<?php

namespace App\Intake;

use App\Enums\FactoryRequestStatus;
use App\Models\FactoryRequest;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Durable intake: the one place a factory request becomes persistent.
 *
 * Every entry point (HTTP, queue) funnels through here, so all of them record
 * equivalent envelopes identically. Intake performs no interpretation: the
 * request is stored in {@see FactoryRequestStatus::Received} and semantic
 * qualification happens later.
 */
class RequestIntake
{
    /**
     * @throws ConflictingSubmissionException when an external ID is reused
     *                                        with different content.
     */
    public function record(IntakePayload $payload): IntakeResult
    {
        if ($payload->externalId === null) {
            return new IntakeResult($this->create($payload), created: true);
        }

        if ($existing = $this->findByExternalId($payload->externalId)) {
            return new IntakeResult($this->reconcile($existing, $payload), created: false);
        }

        try {
            return new IntakeResult($this->create($payload), created: true);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent delivery of the same submission won the race.
            $existing = $this->findByExternalId($payload->externalId);

            if ($existing === null) {
                throw $exception;
            }

            return new IntakeResult($this->reconcile($existing, $payload), created: false);
        }
    }

    private function create(IntakePayload $payload): FactoryRequest
    {
        return FactoryRequest::create([
            'external_id' => $payload->externalId,
            'payload' => $payload->originalPayload(),
            'payload_hash' => $payload->hash(),
            'status' => FactoryRequestStatus::Received,
        ]);
    }

    private function findByExternalId(string $externalId): ?FactoryRequest
    {
        return FactoryRequest::query()->where('external_id', $externalId)->first();
    }

    /**
     * A repeat of a known submission returns the original record untouched;
     * a different payload under the same ID is a conflict, never an overwrite.
     */
    private function reconcile(FactoryRequest $existing, IntakePayload $payload): FactoryRequest
    {
        if (! hash_equals((string) $existing->payload_hash, $payload->hash())) {
            throw new ConflictingSubmissionException($existing);
        }

        return $existing;
    }
}
