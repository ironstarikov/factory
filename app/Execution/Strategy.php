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
 * - Report uncertainty as {@see StrategyOutcome::Interrupted}. When engineering
 *   work may still be running, or may have had effects nobody observed, that is
 *   the answer; an exception that escapes is recorded as an operational failure.
 * - Do not write the request's lifecycle. Return a result instead.
 * - The result is served to API callers; see {@see StrategyResult}.
 */
interface Strategy
{
    public function execute(FactoryRequest $request, PreparedWorkspace $workspace): StrategyResult;
}
