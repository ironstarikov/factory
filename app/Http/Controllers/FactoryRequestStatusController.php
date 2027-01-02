<?php

namespace App\Http\Controllers;

use App\Execution\ExecutionFailure;
use App\Execution\StrategyResult;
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
 *
 * Workspace preparation adds its own withholdings, for the same reason and one
 * more. A caller is told that an environment was prepared, at which commit and
 * on which working branch; it is not told where that environment is on the
 * Factory host, what container it runs in, how that container is configured, or
 * what any subprocess printed. None of that is a fact about the caller's
 * request, and all of it describes the installation.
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

            // Workspace preparation. The workspace identifier is reserved by
            // the claim, so it appears as soon as a request becomes
            // `preparing`; the commit appears once source acquisition has
            // succeeded; the preparation timestamp only once the whole
            // environment is ready.
            //
            // The working branch is derived from the workspace identifier by
            // the Factory's own naming convention — it is the one branch this
            // request's work may ever use, and it exists locally only: nothing
            // in preparation pushes anything.
            //
            // What is deliberately absent: `workspace_path`, which is an
            // absolute path on the Factory host, and `workspace_environment`,
            // which is the container identity, mount point, development user
            // and Dev Container identity labels of the environment. Those are
            // for an operator at a terminal, not for a caller.
            'workspace_id' => $request->workspace_id,
            'source_commit' => $request->source_commit,
            'working_branch' => $request->workingBranch(),

            // When execution claimed the request. It says preparation began,
            // not that it finished, and never that the requested engineering
            // objective has been achieved.
            'execution_received_at' => $request->execution_received_at?->toIso8601String(),

            // When source acquisition, environment provisioning and readiness
            // verification all completed. A `prepared` request has an
            // environment — it does not have an answer to the question it
            // asked, and no strategy has run against it.
            //
            // It is also a record of what happened, not a promise about now: a
            // prepared environment can be released, stopped or lost
            // afterwards, and reading this endpoint deliberately does not go
            // and check. Nothing here provisions, reprovisions, recovers or
            // probes anything.
            'workspace_prepared_at' => $request->workspace_prepared_at?->toIso8601String(),

            // Null unless preparation failed operationally. Sanitised to four
            // fields — the phase, a stable type, a sentence and a timestamp —
            // by a whitelist, so the container identity and diagnostics path
            // the record also carries for operators stay out of the response.
            'execution_failure' => ExecutionFailure::sanitised($request->execution_failure),

            // The strategy's execution, all null until it is claimed. A start
            // with no finish is either running or was interrupted, and nothing
            // here goes and finds out which. The result is whitelisted, and the
            // execution identifier is withheld like the qualification claim's.
            'strategy_started_at' => $request->strategy_started_at?->toIso8601String(),
            'strategy_finished_at' => $request->strategy_finished_at?->toIso8601String(),
            'strategy_duration_ms' => $request->strategy_duration_ms,
            'strategy_result' => StrategyResult::sanitised($request->strategy_result),

            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
        ]);
    }
}
