<?php

namespace App\Jobs;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * The execution entry point: where qualified work arrives.
 *
 * It performs no execution. Step 0 ends at the handover, and this job exists to
 * prove the handover happened and can be consumed — it records receipt on the
 * request and stops. It does not call AI, plan, read a repository, change a
 * file, run a command, deploy anything, or create further work. Nothing about
 * the request's status changes: a received request is still `qualified`,
 * because the requested work has not been performed.
 *
 * Like qualification, it takes nothing but a request ID:
 *
 *   ExecuteFactoryRequest::dispatch($factoryRequest->id);
 *
 * Everything it needs to know it reads from the persisted request. The queue
 * payload is never a source of work information: a strategy identifier,
 * instructions or context arriving through the message would be a second,
 * unvalidated route into execution, and only what qualification committed is
 * authoritative.
 *
 * Eligibility is re-checked on delivery, because the message proves only that
 * something once dispatched it. A request that no longer exists, is not
 * `qualified`, carries an unsupported strategy or carries a decision that is
 * not an acceptance is rejected and acknowledged: redelivery cannot make any of
 * those true, so retrying would only repeat the same rejection.
 */
class ExecuteFactoryRequest implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $factoryRequestId,
    ) {
        $this->onQueue(config('factory.execution.queue'));
    }

    public function handle(): void
    {
        $request = FactoryRequest::find($this->factoryRequestId);

        if ($request === null) {
            Log::warning('Rejected an execution delivery for an unknown factory request.', [
                'factory_request_id' => $this->factoryRequestId,
            ]);

            return;
        }

        if (! $this->isEligible($request)) {
            return;
        }

        if (! $request->recordExecutionReceipt()) {
            // Either a redelivery of a receipt already recorded, or the request
            // moved out of `qualified` between the checks above and the write.
            // Both mean this delivery must do nothing.
            Log::info('Ignored a duplicate execution delivery for a factory request.', [
                'factory_request_id' => $request->id,
                'execution_received_at' => $request->execution_received_at?->toIso8601String(),
            ]);

            return;
        }

        Log::info('Execution received a qualified factory request.', [
            'factory_request_id' => $request->id,
            'strategy' => $request->strategy,
        ]);
    }

    /**
     * Whether the persisted request really is accepted, qualified work.
     *
     * Each rejection is logged with the fact that failed, so an operator can
     * tell a mis-dispatched request from one that was reset underneath a
     * message still sitting in the queue.
     */
    private function isEligible(FactoryRequest $request): bool
    {
        if ($request->status !== FactoryRequestStatus::Qualified) {
            Log::warning('Rejected an execution delivery for a factory request that is not qualified.', [
                'factory_request_id' => $request->id,
                'status' => $request->status->value,
            ]);

            return false;
        }

        if (QualificationStrategy::tryFrom((string) $request->strategy) === null) {
            Log::warning('Rejected an execution delivery for a factory request with an unsupported strategy.', [
                'factory_request_id' => $request->id,
                'strategy' => $request->strategy,
            ]);

            return false;
        }

        if (($request->qualification_result['accepted'] ?? null) !== true) {
            Log::warning('Rejected an execution delivery for a factory request whose decision is not an acceptance.', [
                'factory_request_id' => $request->id,
            ]);

            return false;
        }

        return true;
    }
}
