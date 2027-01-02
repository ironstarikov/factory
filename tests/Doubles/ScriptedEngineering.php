<?php

namespace Tests\Doubles;

use App\Execution\StrategyExecution;
use App\Models\FactoryRequest;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\InvocationOutcome;
use Closure;

/**
 * An engineering operation whose work is the closure a test gives it.
 *
 * Admission is the real one, so a strategy's limits hold here as they do in
 * production. Nothing is installed, started or submitted.
 */
class ScriptedEngineering extends EngineeringOperation
{
    /** @var array<int, array<string, mixed>> What each admitted invocation was asked for. */
    public array $asked = [];

    /** @param  Closure(int, FactoryRequest, StrategyExecution): InvocationOutcome  $script  Given which invocation this is, from one. */
    public function __construct(private readonly Closure $script) {}

    public function invoke(
        FactoryRequest $request,
        string $agent,
        string $prompt,
        ?string $model = null,
        ?string $variant = null,
        ?string $sessionId = null,
        ?int $deadlineMs = null,
        bool $publish = false,
        ?StrategyExecution $strategy = null,
        bool $conclude = false,
    ): InvocationOutcome {
        $strategy->admit($publish);
        $this->asked[] = compact('agent', 'prompt', 'model', 'sessionId', 'publish', 'conclude');

        return ($this->script)(count($this->asked), $request, $strategy);
    }
}
