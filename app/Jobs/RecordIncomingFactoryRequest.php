<?php

namespace App\Jobs;

use App\Intake\ConflictingSubmissionException;
use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use App\Intake\RequestIntake;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Queue-based intake entry point.
 *
 * Message contract — the job payload is a single associative array using the
 * same envelope as the HTTP endpoint:
 *
 *   RecordIncomingFactoryRequest::dispatch([
 *       'request'     => 'Fix the session expiration bug',
 *       'context'     => ['repository' => 'my-application'],  // optional
 *       'external_id' => 'submission-123',                    // optional
 *   ]);
 *
 * Acknowledgement semantics: the job is only acknowledged (deleted from the
 * queue) once the request is durably recorded, or once the envelope has been
 * judged permanently unprocessable. Retryable failures — a database outage,
 * for instance — propagate so the queue redelivers the message.
 */
class RecordIncomingFactoryRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @param array<string, mixed> $envelope */
    public function __construct(public readonly array $envelope) {}

    public function handle(RequestIntake $intake): void
    {
        try {
            $payload = IntakePayload::fromArray($this->envelope);
        } catch (MalformedEnvelopeException $exception) {
            // Transport-level rejection: redelivery cannot make this valid.
            Log::warning('Rejected malformed factory request envelope from queue.', [
                'errors' => $exception->errors,
            ]);

            $this->fail($exception);

            return;
        }

        try {
            $result = $intake->record($payload);
        } catch (ConflictingSubmissionException $exception) {
            // The prior record stands; retrying would not change the outcome.
            Log::warning('Rejected conflicting factory request submission from queue.', [
                'external_id' => $exception->existing->external_id,
                'factory_request_id' => $exception->existing->id,
            ]);

            $this->fail($exception);

            return;
        }

        Log::info($result->created
            ? 'Recorded factory request from queue.'
            : 'Received a repeat delivery of an already recorded factory request.',
            ['factory_request_id' => $result->request->id]);
    }
}
