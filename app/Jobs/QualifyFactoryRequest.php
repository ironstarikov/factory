<?php

namespace App\Jobs;

use App\Models\FactoryRequest;
use App\Qualification\InputTooLargeException;
use App\Qualification\QualificationConfigurationException;
use App\Qualification\QualificationDecision;
use App\Qualification\RequestQualificationAgent;
use App\Qualification\UnavailableTargetException;
use App\Queue\InternalQueue;
use Illuminate\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Qualifies one recorded factory request.
 *
 * Independently executable: it takes nothing but a request ID, so it can be
 * dispatched by hand or re-dispatched for a request whose qualification was
 * interrupted. Intake dispatches it for every newly recorded request, in the
 * same transaction that records it.
 *
 *   QualifyFactoryRequest::dispatch($factoryRequest->id);
 *
 * An accepted decision hands the request to {@see ExecuteFactoryRequest}, and
 * that handover is atomic with the decision itself. A denied or failed request
 * is never handed over.
 *
 * The target is rechecked, cheaply, before the provider is called. Admission
 * established it when the request was recorded; a repository can be disabled
 * between then and now, and a request recorded before targeting became
 * mandatory has no target at all. Either way the request is failed without an
 * AI call and without an execution handover — an administrative fact, recorded
 * through the same guarded failure mechanism as any other, and never dressed up
 * as the Factory denying the request on its merits.
 *
 * Failure policy. A semantic denial is a *successful* run with a negative
 * outcome and never retries. Everything that prevents the Factory from
 * reaching a decision — provider outage, rate limit, malformed or
 * contradictory response, a strategy the Factory does not support — throws, so
 * the queue retries it a bounded number of times, and the request is marked
 * `failed` only once those retries are exhausted. A configuration error that
 * no retry can fix fails the job immediately, as does a provider that says
 * outright that the input exceeds the model's context window: an unchanged
 * request will not fit on the next attempt either.
 */
class QualifyFactoryRequest implements ShouldQueue
{
    use Queueable;

    /** Identifies this attempt's claim on the request across its own retries. */
    public readonly string $claimId;

    /**
     * Per-attempt wall-clock limit, read by the worker from this property.
     *
     * It must comfortably exceed the agent's own HTTP timeout so that a slow
     * provider surfaces as a provider error the job can retry, rather than as
     * a killed worker that leaves the claim to expire.
     */
    public int $timeout;

    public function __construct(
        public readonly string $factoryRequestId,
        ?string $claimId = null,
    ) {
        $this->claimId = $claimId ?? (string) Str::ulid();
        $this->timeout = (int) config('factory.qualification.job_timeout');

        $this->onQueue(config('factory.qualification.queue'));
    }

    public function tries(): int
    {
        return (int) config('factory.qualification.tries');
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return array_map(intval(...), config('factory.qualification.backoff'));
    }

    public function handle(RequestQualificationAgent $agent): void
    {
        $request = FactoryRequest::find($this->factoryRequestId);

        if ($request === null) {
            // Nothing to qualify; redelivery cannot bring the record back.
            Log::warning('Cannot qualify an unknown factory request.', [
                'factory_request_id' => $this->factoryRequestId,
            ]);

            return;
        }

        if (! $request->claimForQualification($this->claimId, (int) config('factory.qualification.lease'))) {
            // Already decided, or another attempt is actively holding it: a
            // duplicate delivery must not re-run or overwrite qualification.
            Log::info('Skipped qualification of a factory request that is not claimable.', [
                'factory_request_id' => $request->id,
                'status' => $request->status->value,
            ]);

            return;
        }

        try {
            $this->assertTargetIsAvailable($request);
        } catch (UnavailableTargetException $exception) {
            Log::error('Refused to qualify a factory request whose repository target is unavailable.', [
                'factory_request_id' => $request->id,
                'repository_id' => $request->repository_id,
            ]);

            // Permanent: no retry re-enables a repository, and the request is
            // resumed by the documented manual reset once a sysadmin has.
            $this->fail($exception);

            return;
        }

        try {
            $this->assertProviderIsConfigured($agent);
        } catch (QualificationConfigurationException $exception) {
            Log::error('Qualification is misconfigured.', [
                'factory_request_id' => $request->id,
                'reason' => $exception->getMessage(),
            ]);

            $this->fail($exception);

            return;
        }

        try {
            $response = $agent->prompt(RequestQualificationAgent::promptFor($request));
        } catch (RequestException $exception) {
            if (! InputTooLargeException::describes($exception)) {
                throw $exception;
            }

            // The provider itself says the prompt is too large for the model.
            // Retrying would send the identical prompt to the identical model,
            // so this fails now rather than three times.
            $tooLarge = InputTooLargeException::forProvider($agent->provider(), $exception);

            Log::error('Qualification input exceeds the provider context window.', [
                'factory_request_id' => $request->id,
                'provider' => $agent->provider(),
            ]);

            $this->fail($tooLarge);

            return;
        }

        $decision = QualificationDecision::fromStructuredResponse($response->structured);

        // The AI call is over before the transaction opens: a provider is never
        // waited on with a transaction held.
        if (! $this->commitDecision($request, $decision)) {
            // The claim was taken over while the provider was answering.
            Log::warning('Discarded a qualification decision for a request claimed by another attempt.', [
                'factory_request_id' => $request->id,
            ]);

            return;
        }

        Log::info('Qualified a factory request.', [
            'factory_request_id' => $request->id,
            'status' => $request->status->value,
            'strategy' => $decision->strategy?->value,
        ]);

        if ($decision->accepted) {
            Log::info('Scheduled the execution handoff for a qualified factory request.', [
                'factory_request_id' => $request->id,
                'queue' => config('factory.execution.queue'),
            ]);
        }
    }

    /**
     * Persist the decision and, when it accepts the request, hand it to
     * execution — as one transaction.
     *
     * Either the request is `qualified` with its strategy, its result and an
     * execution job waiting for it, or none of those happened. A request left
     * `qualified` with no execution job would look like a completed handover
     * and would be found only by hand; a failure inserting that job therefore
     * takes the decision down with it and surfaces to the queue, which retries
     * the attempt under the claim it still holds.
     *
     * The claim guard is inside the transaction: the conditional UPDATE in
     * {@see FactoryRequest::recordQualificationDecision()} is what decides
     * whether this attempt still owns the request, so an attempt that lost
     * ownership writes nothing and dispatches nothing. A redelivery after a
     * successful handover fails the same guard — the request is no longer
     * `qualifying` — so no second execution job is ever created.
     *
     * Denied requests are never dispatched: only an accepted decision reaches
     * the dispatch, and nothing else in the application dispatches execution.
     */
    private function commitDecision(FactoryRequest $request, QualificationDecision $decision): bool
    {
        return InternalQueue::transaction(
            $request->getConnectionName(),
            function () use ($request, $decision): bool {
                if (! $request->recordQualificationDecision($decision, $this->claimId)) {
                    return false;
                }

                if ($decision->accepted) {
                    app(Dispatcher::class)->dispatch(new ExecuteFactoryRequest($request->id));
                }

                return true;
            },
        );
    }

    /**
     * Mark the request failed once the queue has given up on this job.
     *
     * Reached both when the retries are exhausted and when a permanent
     * configuration error failed the job outright.
     */
    public function failed(?Throwable $exception): void
    {
        $request = FactoryRequest::find($this->factoryRequestId);

        if ($request === null) {
            return;
        }

        if (! $request->recordQualificationFailure($exception, $this->attempts(), $this->claimId)) {
            return;
        }

        Log::error('Qualification failed for a factory request.', [
            'factory_request_id' => $request->id,
            'attempts' => $this->attempts(),
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }

    /**
     * Confirm the request still has a target the Factory may work on.
     *
     * Two inexpensive database questions and nothing else: does the request
     * carry a repository association and an effective reference, and does that
     * repository remain administratively available. No GitHub call, no clone,
     * no credential decryption and no reference lookup — this is the same
     * mechanical check intake made, asked again because availability can
     * change, and workspace preparation will ask it once more before acting.
     *
     * @throws UnavailableTargetException
     */
    private function assertTargetIsAvailable(FactoryRequest $request): void
    {
        if (! $request->hasTarget()) {
            throw UnavailableTargetException::untargeted($request->id);
        }

        $repository = $request->repository()->first();

        if ($repository === null || ! $repository->isAvailableForWork()) {
            throw UnavailableTargetException::unavailableRepository((string) $request->repository_id);
        }
    }

    /**
     * @throws QualificationConfigurationException
     */
    private function assertProviderIsConfigured(RequestQualificationAgent $agent): void
    {
        $provider = $agent->provider();
        $configuration = config('ai.providers.'.$provider);

        if (! is_array($configuration)) {
            throw QualificationConfigurationException::unknownProvider($provider);
        }

        if (blank($configuration['key'] ?? null)) {
            throw QualificationConfigurationException::missingCredentials($provider);
        }
    }
}
