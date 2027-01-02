<?php

namespace App\Execution;

use App\Models\EngineeringInvocation;
use App\OpenCode\EvidenceReconciliation;
use App\OpenCode\InvocationMetrics;
use App\OpenCode\Metric;
use Throwable;

/**
 * What one strategy execution's invocations are estimated to have cost.
 *
 * Adds up what {@see InvocationMetrics} already derives for each of them, and
 * calculates nothing of its own. Each invocation is charged only for its own
 * part of a continued session, so a session's history is not counted again.
 *
 * An invocation whose cost is not wholly known leaves the sum without a value.
 * What is known of it is still under `atLeast`.
 */
final class StrategyExpenditure
{
    /**
     * Resolved invocations do not change, and reading a journal is not free.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $settled = [];

    public function __construct(private readonly EvidenceReconciliation $reconciliation) {}

    /**
     * @param  iterable<EngineeringInvocation>  $invocations
     * @return array{estimated: Metric, native_reported: Metric}
     */
    public function of(iterable $invocations): array
    {
        $reports = [];

        foreach ($invocations as $invocation) {
            $reports[] = $this->settled[$invocation->getKey()] ?? $this->report($invocation);
        }

        return [
            'estimated' => $this->sum($reports, 'estimated'),
            'native_reported' => $this->sum($reports, 'native_reported'),
        ];
    }

    /** @return array<string, mixed> */
    private function report(EngineeringInvocation $invocation): array
    {
        if (! $invocation->isResolved()) {
            return $this->nothingKnown('invocation_unresolved');
        }

        try {
            $expenditure = InvocationMetrics::of($invocation, $this->reconciliation)['expenditure'];
        } catch (Throwable $exception) {
            report($exception);

            return $this->nothingKnown('expenditure_not_derivable');
        }

        return $this->settled[$invocation->getKey()] = $expenditure['currency'] === StrategyConstraints::CURRENCY
            ? ['estimated' => $expenditure['estimated']['total'], 'native_reported' => $expenditure['native_reported']['total']]
            : $this->nothingKnown('another_currency');
    }

    /** @return array<string, Metric> */
    private function nothingKnown(string $because): array
    {
        return array_fill_keys(['estimated', 'native_reported'], Metric::unavailable($because));
    }

    /** @param  array<int, array<string, mixed>>  $reports */
    private function sum(array $reports, string $figure): Metric
    {
        $readings = [];
        $because = [];

        foreach (array_column($reports, $figure) as $metric) {
            // Nothing was submitted, which is known to have cost nothing.
            if ($metric->state === Metric::NOT_APPLICABLE) {
                continue;
            }

            $readings[] = [$metric->value ?? $metric->atLeast, 'invocation', $metric->because[0] ?? 'not_reported'];
            array_push($because, ...$metric->because);
        }

        return Metric::amount($readings, whole: true, because: array_values(array_unique($because)));
    }
}
