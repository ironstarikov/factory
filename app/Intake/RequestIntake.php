<?php

namespace App\Intake;

use App\Enums\FactoryRequestStatus;
use App\Jobs\QualifyFactoryRequest;
use App\Models\FactoryRequest;
use App\Models\Repository;
use App\Queue\InternalQueue;
use App\Queue\UnsupportedInternalQueueException;
use App\Workspaces\GitReference;
use Illuminate\Bus\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Durable intake: the one place a factory request becomes persistent.
 *
 * Every entry point (HTTP, queue) funnels through here, so all of them record
 * equivalent envelopes identically. Intake performs no interpretation: the
 * request is stored in {@see FactoryRequestStatus::Received} and semantic
 * qualification is scheduled to happen later, on a worker.
 *
 * Scheduling lives here rather than in the controller and the queued job,
 * because it is part of becoming a recorded request: an entry point that forgot
 * the dispatch would leave work the Factory never looks at again. Both entry
 * points therefore get it by using intake at all.
 *
 * Recording and scheduling are one transaction — see {@see InternalQueue}. A
 * request is never committed without the qualification job that carries it
 * forward, and a qualification job is never published for a request that was
 * not committed.
 *
 * Only a newly created request is scheduled. A repeat of a known submission
 * returns the existing record and schedules nothing, whatever state that record
 * is in: restarting a denied, failed, qualifying or already qualified request
 * is an operator's decision, never a side effect of a caller resubmitting.
 *
 * Admission. A *new* request is admitted only against a repository the registry
 * says the Factory may work on, and is recorded with one effective Git
 * reference. That decision is mechanical and reads nothing but persisted
 * registry columns: no GitHub call, no clone, no credential decryption, no
 * remote reference lookup, no environment provisioning and no AI. The presence
 * of a past successful verification is what admission asks for — not a fresh
 * one, and not one covering the repository's latest commit.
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
     * A recognised repeat is answered before any admission check: the request
     * it names is already recorded, and whether its repository is still enabled
     * today has no bearing on what that record says. Admission governs new work
     * only.
     *
     * @throws ConflictingSubmissionException when either identifier is reused
     *                                        with different content.
     * @throws UnavailableRepositoryException when a new submission names a
     *                                        repository the Factory will not
     *                                        work on.
     */
    public function record(IntakePayload $payload, ?string $submissionId = null): IntakeResult
    {
        if ($payload->externalId === null && $submissionId === null) {
            return new IntakeResult($this->recordAndSchedule($payload, null), created: true);
        }

        if ($existing = $this->findBySubmissionIdentity($payload->externalId, $submissionId)) {
            return new IntakeResult($this->recogniseDuplicate($existing, $payload), created: false);
        }

        try {
            return new IntakeResult($this->recordAndSchedule($payload, $submissionId), created: true);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent delivery of the same submission won the race; the
            // unique index on either identifier is what detected it. The losing
            // insert took its own qualification job down with it, because both
            // were in the transaction that just rolled back.
            $existing = $this->findBySubmissionIdentity($payload->externalId, $submissionId);

            if ($existing === null) {
                throw $exception;
            }

            return new IntakeResult($this->recogniseDuplicate($existing, $payload), created: false);
        }
    }

    /**
     * Commit a new request and its initial qualification job together.
     *
     * @throws UnsupportedInternalQueueException when the configured
     *                                           queue cannot make
     *                                           this atomic.
     */
    private function recordAndSchedule(IntakePayload $payload, ?string $submissionId): FactoryRequest
    {
        // Before the transaction, and before anything is written: a rejected
        // submission must leave no request and no qualification job behind.
        $targetRef = $this->admit($payload);

        $request = InternalQueue::transaction(
            (new FactoryRequest)->getConnectionName(),
            function () use ($payload, $submissionId, $targetRef): FactoryRequest {
                $request = $this->create($payload, $submissionId, $targetRef);

                // Dispatched through the bus rather than through a pending
                // dispatch, so the insert happens here, inside the transaction,
                // rather than whenever a pending object is destroyed.
                app(Dispatcher::class)->dispatch(new QualifyFactoryRequest($request->id));

                return $request;
            },
        );

        Log::info('Recorded a factory request and scheduled its qualification.', [
            'factory_request_id' => $request->id,
            'repository_id' => $request->repository_id,
            'target_ref' => $request->target_ref,
            'queue' => config('factory.qualification.queue'),
        ]);

        return $request;
    }

    private function create(IntakePayload $payload, ?string $submissionId, string $targetRef): FactoryRequest
    {
        return FactoryRequest::create([
            'external_id' => $payload->externalId,
            'submission_id' => $submissionId,
            'repository_id' => $payload->repositoryId,
            'target_ref' => $targetRef,
            'payload' => $payload->originalPayload(),
            'payload_hash' => $payload->hash(),
            'status' => FactoryRequestStatus::Received,
        ]);
    }

    /**
     * Admit a new submission against the registry, and settle its target.
     *
     * Four questions, all answered from columns already in the database: is the
     * repository registered, is it enabled, has it ever passed verification,
     * and does it have a credential stored. None of them is answered by talking
     * to GitHub, cloning anything or decrypting the credential — a repository
     * the Factory cannot currently reach is a failure for workspace
     * preparation to report, not something intake pretends to know.
     *
     * The repository's registration revision is deliberately not consulted. It
     * is the registry's concurrency control, not a freshness requirement: a
     * repository whose credential was replaced after it was verified is still
     * an administratively available repository.
     *
     * @return string The effective Git reference to record.
     *
     * @throws UnavailableRepositoryException
     */
    private function admit(IntakePayload $payload): string
    {
        $repository = Repository::find($payload->repositoryId);

        if ($repository === null) {
            throw $this->rejected($payload->repositoryId, UnavailableRepositoryException::notRegistered($payload->repositoryId));
        }

        if (! $repository->enabled) {
            throw $this->rejected($repository->id, UnavailableRepositoryException::disabled($repository->id));
        }

        if (! $repository->hasBeenVerified()) {
            throw $this->rejected($repository->id, UnavailableRepositoryException::notVerified($repository->id));
        }

        if (! $repository->hasCredentials()) {
            throw $this->rejected($repository->id, UnavailableRepositoryException::withoutCredentials($repository->id));
        }

        return $this->effectiveReference($payload, $repository);
    }

    /**
     * The reference this request is recorded against, settled now and for good.
     *
     * A supplied reference is used as submitted — it was validated for syntax
     * when the envelope was built. An omitted one means the repository's
     * registered default branch *as it stands at this moment*: the value is
     * persisted on the request, so an administrator later changing the default
     * branch does not retarget work that was already admitted.
     *
     * This settles which reference to ask for, and nothing more. It is not
     * resolved to a commit, and whether it exists in the remote is unknown
     * until workspace preparation looks.
     *
     * @throws UnavailableRepositoryException
     */
    private function effectiveReference(IntakePayload $payload, Repository $repository): string
    {
        if ($payload->ref !== null) {
            return $payload->ref;
        }

        $default = (string) $repository->default_branch;

        if (! GitReference::isValid($default)) {
            throw $this->rejected($repository->id, UnavailableRepositoryException::unusableDefaultBranch($repository->id));
        }

        return $default;
    }

    private function rejected(string $repositoryId, UnavailableRepositoryException $exception): UnavailableRepositoryException
    {
        Log::warning('Refused a new factory request against an unavailable repository.', [
            'repository_id' => $repositoryId,
            'reason' => $exception->reason,
        ]);

        return $exception;
    }

    /**
     * A known submission delivered again: the existing record, nothing else.
     *
     * No qualification is scheduled. The request already had its initial job,
     * and whatever has become of it since is not a caller's to restart.
     */
    private function recogniseDuplicate(FactoryRequest $existing, IntakePayload $payload): FactoryRequest
    {
        $request = $this->reconcile($existing, $payload);

        Log::info('Recognised a repeat submission of an already recorded factory request.', [
            'factory_request_id' => $request->id,
            'status' => $request->status->value,
        ]);

        return $request;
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
