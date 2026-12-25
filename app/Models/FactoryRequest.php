<?php

namespace App\Models;

use App\Enums\FactoryRequestStatus;
use App\Intake\ImmutablePayloadException;
use App\Qualification\InputTooLargeException;
use App\Qualification\QualificationConfigurationException;
use App\Qualification\QualificationDecision;
use Database\Factories\FactoryRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * A request submitted to the Factory.
 *
 * One entity holds both the immutable original submission (`payload`,
 * `external_id`, `submission_id`) and the mutable qualification metadata
 * (`status`, `strategy`, `qualification_result`).
 */
#[Fillable(['external_id', 'submission_id', 'payload', 'payload_hash', 'status', 'strategy', 'qualification_result'])]
class FactoryRequest extends Model
{
    /** @use HasFactory<FactoryRequestFactory> */
    use HasFactory, HasUlids;

    /** Attributes that may never change once the request has been recorded. */
    public const IMMUTABLE_ATTRIBUTES = ['id', 'external_id', 'submission_id', 'payload', 'payload_hash'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'qualification_result' => 'array',
            'status' => FactoryRequestStatus::class,
            'qualification_started_at' => 'datetime',
            'execution_received_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $request): void {
            foreach (self::IMMUTABLE_ATTRIBUTES as $attribute) {
                if ($request->isDirty($attribute)) {
                    throw new ImmutablePayloadException($attribute);
                }
            }
        });
    }

    /** The natural-language request exactly as it was submitted. */
    public function originalRequest(): string
    {
        return $this->payload['request'];
    }

    /**
     * The submitted context, exactly as it arrived.
     *
     * Any JSON object or array, nested to any depth, with unknown fields
     * preserved. An empty array means no context was submitted — the two are
     * not distinguished, because nothing acts on the difference.
     */
    public function originalContext(): array
    {
        return $this->payload['context'] ?? [];
    }

    /** Qualification has reached a decision that must not be revisited. */
    public function hasTerminalQualification(): bool
    {
        return in_array($this->status, [
            FactoryRequestStatus::Qualified,
            FactoryRequestStatus::Denied,
        ], strict: true);
    }

    /**
     * Atomically take ownership of this request for qualification.
     *
     * The guard is the WHERE clause, not a read-then-write in PHP, so two
     * workers racing for the same request cannot both proceed. A request is
     * claimable when it is still `received`, when this very attempt already
     * holds it (an ordinary job retry), or when a previous claim has outlived
     * the lease because the worker holding it never came back.
     *
     * Returns false when the request is already decided or held by someone
     * else, in which case this attempt must do nothing at all.
     */
    public function claimForQualification(string $claimId, int $leaseSeconds): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where(function ($query) use ($claimId, $leaseSeconds): void {
                $query->where('status', FactoryRequestStatus::Received->value)
                    ->orWhere(fn ($query) => $query
                        ->where('status', FactoryRequestStatus::Qualifying->value)
                        ->where('qualification_claim_id', $claimId))
                    ->orWhere(fn ($query) => $query
                        ->where('status', FactoryRequestStatus::Qualifying->value)
                        ->where('qualification_started_at', '<=', now()->subSeconds($leaseSeconds)));
            })
            ->update([
                'status' => FactoryRequestStatus::Qualifying->value,
                'qualification_claim_id' => $claimId,
                'qualification_started_at' => now(),
                'updated_at' => now(),
            ]) === 1;

        if ($claimed) {
            $this->refresh();
        }

        return $claimed;
    }

    /**
     * Record a validated decision, ending qualification.
     *
     * Guarded by the same claim: a worker whose lease expired and was taken
     * over cannot come back and overwrite the decision of the worker that
     * replaced it.
     */
    public function recordQualificationDecision(QualificationDecision $decision, string $claimId): bool
    {
        return $this->writeQualificationOutcome($claimId, [
            'status' => $decision->accepted
                ? FactoryRequestStatus::Qualified->value
                : FactoryRequestStatus::Denied->value,
            'strategy' => $decision->strategy?->value,
            'qualification_result' => $this->encodeQualificationResult($decision->toArray()),
        ]);
    }

    /**
     * Record that qualification could not be completed for technical reasons.
     *
     * What is kept is deliberately thin: the exception type, a description the
     * Factory wrote itself, and the attempt count. Nothing derived from a
     * provider response, a request body or an exception's own message reaches
     * this column — see {@see self::safeFailureMessage()}.
     */
    public function recordQualificationFailure(?Throwable $exception, int $attempts, string $claimId): bool
    {
        return $this->writeQualificationOutcome($claimId, [
            'status' => FactoryRequestStatus::Failed->value,
            'strategy' => null,
            'qualification_result' => $this->encodeQualificationResult([
                'accepted' => null,
                'strategy' => null,
                'failure' => [
                    'type' => $exception === null ? 'Unknown' : class_basename($exception),
                    'message' => self::safeFailureMessage($exception),
                    'attempts' => $attempts,
                ],
            ]),
        ]);
    }

    /**
     * A failure description safe to persist and to serve over the API.
     *
     * Only messages the Factory composed itself are kept verbatim, and those
     * interpolate nothing but a configured provider name. Every other message
     * is replaced by the exception's class name alone.
     *
     * The AI SDK's exceptions are not treated as safe. Their messages are
     * written by the SDK, not by this application, and nothing stops one from
     * quoting the provider's response — which may echo the prompt, and with it
     * the submitted context. A qualification result is read back by callers
     * over the status endpoint, so it is the wrong place to take that chance.
     * Operational detail lives in the log and the failed-jobs table instead.
     */
    private static function safeFailureMessage(?Throwable $exception): string
    {
        if ($exception === null) {
            return 'Qualification did not complete.';
        }

        $authoredHere = $exception instanceof QualificationConfigurationException
            || $exception instanceof InputTooLargeException;

        return $authoredHere
            ? $exception->getMessage()
            : sprintf('Qualification failed with a [%s].', class_basename($exception));
    }

    /**
     * Record, once, that the execution entry point received this request.
     *
     * The guard is the WHERE clause: the request must still be `qualified` and
     * must not already carry a receipt. A redelivered execution message
     * therefore writes nothing and keeps the original timestamp, and a request
     * an operator has since reset is not marked as handed over.
     *
     * Receipt is not progress. The status is deliberately left alone: the
     * handover was consumed, the requested work has not been performed.
     */
    public function recordExecutionReceipt(): bool
    {
        $written = static::query()
            ->whereKey($this->getKey())
            ->where('status', FactoryRequestStatus::Qualified->value)
            ->whereNull('execution_received_at')
            ->update([
                'execution_received_at' => now(),
                'updated_at' => now(),
            ]) === 1;

        $this->refresh();

        return $written;
    }

    /** @param  array<string, mixed>  $attributes */
    private function writeQualificationOutcome(string $claimId, array $attributes): bool
    {
        $written = static::query()
            ->whereKey($this->getKey())
            ->where('status', FactoryRequestStatus::Qualifying->value)
            ->where('qualification_claim_id', $claimId)
            ->update($attributes + ['updated_at' => now()]) === 1;

        if ($written) {
            $this->refresh();
        }

        return $written;
    }

    /** @param  array<string, mixed>  $result */
    private function encodeQualificationResult(array $result): string
    {
        return (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
