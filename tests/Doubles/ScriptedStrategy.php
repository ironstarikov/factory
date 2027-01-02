<?php

namespace Tests\Doubles;

use App\Execution\Strategy;
use App\Execution\StrategyExecution;
use App\Execution\StrategyResult;
use App\Models\FactoryRequest;
use App\Workspaces\PreparedWorkspace;
use Closure;

/** A strategy whose whole methodology is the closure a test gives it. */
class ScriptedStrategy implements Strategy
{
    public int $executions = 0;

    /** @param  Closure(FactoryRequest, PreparedWorkspace, StrategyExecution): StrategyResult  $script */
    public function __construct(private readonly Closure $script) {}

    public function execute(FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution): StrategyResult
    {
        $this->executions++;

        return ($this->script)($request, $workspace, $execution);
    }
}
