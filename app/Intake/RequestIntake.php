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
     * Record a submission, at most once per submission identity.
     *
     * A submission is identified by the caller's own external ID, by the
     * internal submission ID a queued entry point assigns to itself, or by
     * neither. With neither — an HTTP submission that carries no external ID —
     * every call is a new request, because there is nothing to recognise a
     * repeat by and content alone is not identity.
     *
     * @param  string|null  $submissionId  Internal identity of the delivery
     *                                     attempt, so that redelivering it
     *                                     resolves to the same request.
     *
     * @throws ConflictingSubmissionException when either identifier is reused
     *                                        with different content.
     */
    public function record(IntakePayload $payload, ?string $submissionId = null): IntakeResult
    {
        if ($payload->externalId === null && $submissionId === null) {
            return new IntakeResult($this->create($payload, null), created: true);
        }

        if ($existing = $this->findBySubmissionIdentity($payload->externalId, $submissionId)) {
            return new IntakeResult($this->reconcile($existing, $payload), created: false);
        }

        try {
            return new IntakeResult($this->create($payload, $submissionId), created: true);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent delivery of the same submission won the race; the
            // unique index on either identifier is what detected it.
            $existing = $this->findBySubmissionIdentity($payload->externalId, $submissionId);

            if ($existing === null) {
                throw $exception;
            }

            return new IntakeResult($this->reconcile($existing, $payload), created: false);
        }
    }

    private function create(IntakePayload $payload, ?string $submissionId): FactoryRequest
    {
        return FactoryRequest::create([
            'external_id' => $payload->externalId,
            'submission_id' => $submissionId,
            'payload' => $payload->originalPayload(),
            'payload_hash' => $payload->hash(),
            'status' => FactoryRequestStatus::Received,
        ]);
    }

    /**
     * The caller's external ID is tried first: it is the identity the caller
     * reasons about and the only one shared across transports, so two queued
     * jobs that supply the same external ID must still resolve to one request
     * even though each carries its own submission ID.
     */
    private function findBySubmissionIdentity(?string $externalId, ?string $submissionId): ?FactoryRequest
    {
        if ($externalId !== null && $existing = $this->findBy('external_id', $externalId)) {
            return $existing;
        }

        if ($submissionId !== null) {
            return $this->findBy('submission_id', $submissionId);
        }

        return null;
    }

    private function findBy(string $column, string $value): ?FactoryRequest
    {
        return FactoryRequest::query()->where($column, $value)->first();
    }

    /**
     * A repeat of a known submission returns the original record untouched;
     * a different payload under the same ID is a conflict, never an overwrite.
     * This holds for both identifiers: a reused submission ID carrying other
     * content is as much a conflict as a reused external ID.
     */
    private function reconcile(FactoryRequest $existing, IntakePayload $payload): FactoryRequest
    {
        if (! hash_equals((string) $existing->payload_hash, $payload->hash())) {
            throw new ConflictingSubmissionException($existing);
        }

        return $existing;
    }
}
