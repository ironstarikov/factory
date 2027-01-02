<?php

namespace App\Execution;

use App\Enums\StrategyOutcome;
use InvalidArgumentException;
use JsonException;

/**
 * What one strategy concluded, and what it offers in support.
 *
 * Evidence and deliverables are whatever JSON the strategy finds meaningful: a
 * branch and a commit for one that changes code, the text of a report for one
 * that does not. There is no shared schema for either.
 *
 * Everything except the invocation identifiers and the diagnostics is **served
 * to API callers** by {@see self::sanitised()}. A strategy must therefore put no
 * credential, host path, container identity, raw subprocess output or text a
 * model wrote in any of it. Diagnostics are for an administrator and for later
 * work on the same candidate, and still hold no credential.
 */
final readonly class StrategyResult
{
    /**
     * @param  string  $summary  What happened, for a human.
     * @param  string  $terminationReason  Why the strategy stopped where it did.
     * @param  array<array-key, mixed>  $acceptanceEvidence  What the judgement about the objective rests on.
     * @param  array<array-key, mixed>  $deliverables  What was produced, or where it is.
     * @param  array<int, string>  $limitations  What a reader should know the work does not cover.
     * @param  array<int, string>  $unresolvedRequirements  What was asked for and not achieved.
     * @param  array<int, string>  $engineeringInvocationIds  The durable invocations this strategy performed, if any.
     * @param  array<array-key, mixed>  $diagnostics  What is kept and never served, such as findings in an agent's own words.
     *
     * @throws InvalidArgumentException When completion is claimed without evidence.
     * @throws JsonException When something in the result cannot be persisted.
     */
    public function __construct(
        public StrategyOutcome $outcome,
        public string $summary,
        public string $terminationReason,
        public array $acceptanceEvidence = [],
        public array $deliverables = [],
        public array $limitations = [],
        public array $unresolvedRequirements = [],
        public array $engineeringInvocationIds = [],
        public array $diagnostics = [],
    ) {
        if ($outcome === StrategyOutcome::Completed && $acceptanceEvidence === []) {
            throw new InvalidArgumentException(
                'A strategy cannot report completion without the evidence that established it.'
            );
        }

        // Encoded here so that an unpersistable result fails inside the
        // strategy that built it, rather than after the strategy has ended.
        $this->toJson();
    }

    /**
     * The same result, naming every invocation the execution is recorded to have made.
     *
     * @param  array<int, string>  $invocationIds
     */
    public function withInvocations(array $invocationIds): self
    {
        return new self(...[...get_object_vars($this), 'engineeringInvocationIds' => array_values(array_unique([
            ...$invocationIds, ...$this->engineeringInvocationIds,
        ]))]);
    }

    /**
     * The same account of the work, without its conclusion, because
     * engineering work it rests on is not accounted for.
     */
    public function asInterrupted(): self
    {
        if ($this->outcome === StrategyOutcome::Interrupted) {
            return $this;
        }

        return new self(...[
            ...get_object_vars($this),
            'outcome' => StrategyOutcome::Interrupted,
            'terminationReason' => StrategyConstraintReached::UNRESOLVED,
            'limitations' => [...$this->limitations, sprintf(
                'The strategy concluded [%s], and engineering work it began was not established to have ended.',
                $this->outcome->value,
            )],
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome->value,
            'summary' => $this->summary,
            'termination_reason' => $this->terminationReason,
            'acceptance_evidence' => $this->acceptanceEvidence,
            'deliverables' => $this->deliverables,
            'limitations' => $this->limitations,
            'unresolved_requirements' => $this->unresolvedRequirements,
            'engineering_invocation_ids' => $this->engineeringInvocationIds,
            'diagnostics' => $this->diagnostics,
        ];
    }

    /**
     * The result as it is persisted.
     *
     * A stray invalid byte is substituted: reports quote tool output, and one
     * bad character must not cost the result of a whole execution.
     *
     * @throws JsonException
     */
    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * The part of a recorded result that may be served to a caller.
     *
     * A whitelist, like {@see ExecutionFailure::sanitised()}. Invocation
     * identifiers are withheld because they address the Factory's internal
     * records, and diagnostics because a model may have written them.
     *
     * @param  array<string, mixed>|null  $result
     * @return array<string, mixed>|null
     */
    public static function sanitised(?array $result): ?array
    {
        if ($result === null) {
            return null;
        }

        return [
            'outcome' => $result['outcome'] ?? null,
            'summary' => $result['summary'] ?? null,
            'termination_reason' => $result['termination_reason'] ?? null,
            'acceptance_evidence' => $result['acceptance_evidence'] ?? [],
            'deliverables' => $result['deliverables'] ?? [],
            'limitations' => $result['limitations'] ?? [],
            'unresolved_requirements' => $result['unresolved_requirements'] ?? [],
        ];
    }
}
