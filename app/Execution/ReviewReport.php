<?php

namespace App\Execution;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** What an independent reviewer concluded about one candidate, once it has the structure it was asked for. */
final readonly class ReviewReport
{
    public const ACCEPTED = 'accepted';

    public const CHANGES_REQUIRED = 'changes_required';

    public const INCONCLUSIVE = 'inconclusive';

    public const BLOCKING = 'blocking';

    public const MINOR = 'minor';

    /**
     * @param  array<int, string>  $evidence
     * @param  array<int, array{severity: string, location?: string|null, problem: string, action: string}>  $findings
     * @param  array<int, string>  $unresolved
     */
    private function __construct(
        public string $verdict,
        /** The commit it says it reviewed. */
        public string $commit,
        public string $summary,
        public array $evidence,
        public ReportedChecks $checks,
        public array $findings,
        public array $unresolved,
    ) {}

    /**
     * @param  array<string, mixed>  $content
     * @return self|null Null when it is not that structure. Fields nobody asked for are dropped.
     */
    public static function from(array $content): ?self
    {
        $validator = Validator::make($content, [
            'verdict' => ['required', 'string', Rule::in([self::ACCEPTED, self::CHANGES_REQUIRED, self::INCONCLUSIVE])],
            'candidate_commit' => ['required', 'string', 'regex:/\A[0-9a-f]{40}\z/'],
            'summary' => ['required', 'string'],
            'evidence' => ['required', 'list', 'max:50'],
            'evidence.*' => ['required', 'string'],
            'findings' => ['present', 'list', 'max:50'],
            'findings.*.severity' => ['required', 'string', Rule::in([self::BLOCKING, self::MINOR])],
            'findings.*.location' => ['nullable', 'string'],
            'findings.*.problem' => ['required', 'string'],
            'findings.*.action' => ['required', 'string'],
            'unresolved_requirements' => ['present', 'list', 'max:50'],
            'unresolved_requirements.*' => ['required', 'string'],
            ...ReportedChecks::RULES,
        ]);

        if ($validator->fails()) {
            return null;
        }

        $report = $validator->validated();

        return new self(
            $report['verdict'], $report['candidate_commit'], $report['summary'], $report['evidence'],
            new ReportedChecks($report['verification']), $report['findings'], $report['unresolved_requirements'],
        );
    }

    public function count(string $severity): int
    {
        return count(array_filter($this->findings, fn (array $finding): bool => $finding['severity'] === $severity));
    }

    /**
     * Whether the verdict is denied by the rest of the report.
     *
     * An acceptance that names a defect, a failed check or something left
     * undone is not one, and a rejection that names nothing cannot be acted on.
     */
    public function contradictsItself(): bool
    {
        $objections = $this->count(self::BLOCKING) + $this->checks->count(ReportedChecks::FAILED) + count($this->unresolved);

        return match ($this->verdict) {
            self::ACCEPTED => $objections > 0,
            self::CHANGES_REQUIRED => $objections === 0,
            default => false,
        };
    }

    /** Whether it names something that somebody could go and correct. A check that failed says that, and not what. */
    public function actionable(): bool
    {
        return $this->count(self::BLOCKING) > 0 || $this->unresolved !== [];
    }

    /**
     * What stands in the way of acceptance, without what does not.
     *
     * @return array<string, array<int, mixed>>
     */
    public function objections(): array
    {
        return [
            'blocking_findings' => array_values(array_filter(
                $this->findings, fn (array $finding): bool => $finding['severity'] === self::BLOCKING,
            )),
            'unresolved_requirements' => $this->unresolved,
            'failed_checks' => array_values(array_filter(
                $this->checks->checks, fn (array $check): bool => $check['outcome'] === ReportedChecks::FAILED,
            )),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'verdict' => $this->verdict,
            'candidate_commit' => $this->commit,
            'summary' => $this->summary,
            'evidence' => $this->evidence,
            'verification' => $this->checks->checks,
            'findings' => $this->findings,
            'unresolved_requirements' => $this->unresolved,
        ];
    }
}
