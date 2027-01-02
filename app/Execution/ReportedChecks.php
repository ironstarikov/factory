<?php

namespace App\Execution;

/** The verification an agent says it performed, and how it says that went. */
final readonly class ReportedChecks
{
    public const PASSED = 'passed';

    public const FAILED = 'failed';

    /** It fails in the same way without the change. */
    public const ALREADY_FAILING = 'already_failing';

    public const NOT_RUN = 'not_run';

    public const RULES = [
        'verification' => ['present', 'list', 'max:50'],
        'verification.*.check' => ['required', 'string'],
        'verification.*.outcome' => ['required', 'string', 'in:passed,failed,already_failing,not_run'],
        'verification.*.detail' => ['nullable', 'string'],
    ];

    /** @param  array<int, array{check: string, outcome: string, detail?: string|null}>  $checks */
    public function __construct(public array $checks) {}

    public function count(string $outcome): int
    {
        return count(array_filter($this->checks, fn (array $check): bool => $check['outcome'] === $outcome));
    }

    /** @return array<string, int> How many ended in which way, in no words of the agent's. */
    public function counts(): array
    {
        $outcomes = [self::PASSED, self::FAILED, self::ALREADY_FAILING, self::NOT_RUN];

        return array_combine($outcomes, array_map($this->count(...), $outcomes));
    }
}
