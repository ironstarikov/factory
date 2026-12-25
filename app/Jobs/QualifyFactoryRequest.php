<?php

namespace App\Jobs;

use App\Models\FactoryRequest;
use App\Qualification\InputTooLargeException;
use App\Qualification\QualificationConfigurationException;
use App\Qualification\QualificationDecision;
use App\Qualification\RequestQualificationAgent;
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
 * dispatched by hand, by a later intake hook, or re-dispatched for a request
 * whose qualification was interrupted. Connecting it to incoming requests and
 * to execution dispatch is not this milestone's work.
 *
 *   QualifyFactoryRequest::dispatch($factoryRequest->id);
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

        if (! $request->recordQualificationDecision($decision, $this->claimId)) {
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
