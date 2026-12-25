<?php

namespace App\Jobs;

use App\Intake\ConflictingSubmissionException;
use App\Intake\IntakePayload;
use App\Intake\MalformedEnvelopeException;
use App\Intake\RequestIntake;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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
 *
 * Idempotence. Acknowledging only after the write means the queue may deliver
 * the same message again after it has already been recorded — a worker killed
 * between the commit and the acknowledgement is the ordinary case. So every
 * queued submission carries a submission ID, assigned here at construction and
 * serialised with the job, and intake records at most one request per
 * submission ID. The identity belongs to the submission, not to its content:
 * two jobs built separately from identical envelopes stay two requests, which
 * is why the ID is generated once in the constructor and never in handle().
 */
class RecordIncomingFactoryRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Identifies this submission across every delivery of this job.
     *
     * Assigned once, when the job is constructed, and carried through
     * serialisation, retries and redelivery. A caller may supply its own in
     * place of a generated one; it is distinct from the envelope's
     * `external_id` and is never part of the stored payload.
     */
    public readonly string $submissionId;

    /** @param array<string, mixed> $envelope */
    public function __construct(
        public readonly array $envelope,
        ?string $submissionId = null,
    ) {
        $this->submissionId = $submissionId ?? (string) Str::ulid();

        // The configured default, which a caller may still override at dispatch
        // with Laravel's own ->onQueue().
        $this->onQueue(config('factory.intake.queue'));
    }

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
            $result = $intake->record($payload, $this->submissionId);
        } catch (ConflictingSubmissionException $exception) {
            // The prior record stands; retrying would not change the outcome.
            Log::warning('Rejected conflicting factory request submission from queue.', [
                'external_id' => $exception->existing->external_id,
                'submission_id' => $this->submissionId,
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
