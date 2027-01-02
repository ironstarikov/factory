<?php

namespace App\Execution;

use App\Enums\StrategyOutcome;
use App\Models\FactoryRequest;
use App\Workspaces\PreparedWorkspace;

/**
 * An engineering strategy: ordinary, finite PHP that tries to satisfy one
 * qualified request.
 *
 * The strategy owns the methodology — what to do, in which order, whether an
 * engineering agent is involved at all, how the objective is judged and what is
 * delivered. Nothing here prescribes stages, and a strategy that is entirely
 * deterministic is as valid as one that makes several engineering invocations.
 *
 * Implementations are resolved from the container, so collaborators are
 * constructor dependencies. They are listed in {@see StrategyResolver}.
 *
 * What an implementation has to hold to:
 *
 * - `prepared` records that an environment was once ready. Establish that it
 *   still is before relying on it.
 * - Invoke engineering work through the execution it is given. That is what
 *   holds it to its limits; nothing has to be counted or timed here.
 *   {@see StrategyConstraintReached} says that no more may begin.
 * - Report uncertainty the Factory cannot see as
 *   {@see StrategyOutcome::Interrupted}. An engineering invocation that is not
 *   accounted for is recorded as that whatever is returned.
 * - Do not write the request's lifecycle. Return a result instead.
 * - The result is served to API callers; see {@see StrategyResult}.
 */
interface Strategy
{
    public function execute(
        FactoryRequest $request,
        PreparedWorkspace $workspace,
        StrategyExecution $execution,
    ): StrategyResult;
}
