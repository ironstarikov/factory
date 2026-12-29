<?php

namespace App\Http\Controllers;

use App\Models\FactoryRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read the current state of a previously submitted request.
 *
 * Strictly read-only: it reads the persisted row and returns it. It does not
 * qualify, re-dispatch, retry, reset or touch the request in any way — a
 * caller polling this endpoint cannot move a request through its lifecycle,
 * and nothing it does has a side effect on the Factory.
 *
 * It is a separate controller from intake because it is the opposite
 * operation: intake owns the one write path, this owns reading. Neither
 * shares state with the other.
 *
 * What it deliberately withholds: the original payload and context — a caller
 * already knows what it submitted, and echoing a megabyte of context on every
 * status poll serves nobody — and every internal column, including the
 * qualification claim identifier and the queue submission ID, which are
 * mechanics of how the Factory works rather than facts about the request.
 */
class FactoryRequestStatusController extends Controller
{
    public function show(string $factoryRequest): JsonResponse
    {
        $request = FactoryRequest::find($factoryRequest);

        if ($request === null) {
            return response()->json([
                'message' => 'No factory request exists with this ID.',
            ], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'id' => $request->id,
            'external_id' => $request->external_id,

            // The repository this request was admitted against and the
            // effective Git reference settled then — the persisted values, not
            // the repository's current default branch, and never the
            // repository itself: no name, no clone URL, no credential, no
            // verification record and no environment configuration.
            // Both are null for a request recorded before repository
            // targeting became mandatory.
            'repository_id' => $request->repository_id,
            'target_ref' => $request->target_ref,

            'status' => $request->status->value,

            // Null until qualification reaches a decision. A denied request
            // carries its reason here; a failed one carries the safe failure
            // summary the model recorded — exception type, a message that
            // never quotes a provider response, and the attempt count.
            'strategy' => $request->strategy,
            'qualification_result' => $request->qualification_result,

            // Null until the execution entry point has received the request.
            // It says the handover was consumed — not that the requested work
            // has started, progressed or finished. Execution is not
            // implemented, and a received request stays `qualified`.
            'execution_received_at' => $request->execution_received_at?->toIso8601String(),

            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
        ]);
    }
}
