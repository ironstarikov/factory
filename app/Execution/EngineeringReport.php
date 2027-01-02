<?php

namespace App\Execution;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * What the engineering agent claims about its work, once it has the structure
 * it was asked for. None of it was established by the Factory.
 */
final readonly class EngineeringReport
{
    public const ACHIEVED = 'achieved';

    private const OBJECTIVES = [self::ACHIEVED, 'partially_achieved', 'not_achieved'];

    /** @param  array<int, string>  $limitations */
    private function __construct(
        public string $objective,
        public string $summary,
        public ReportedChecks $checks,
        public array $limitations,
    ) {}

    /**
     * @param  array<string, mixed>  $content
     * @return self|null Null when it is not that structure. Fields nobody asked for are dropped.
     */
    public static function from(array $content): ?self
    {
        $validator = Validator::make($content, [
            'objective' => ['required', 'string', Rule::in(self::OBJECTIVES)],
            'summary' => ['required', 'string'],
            'limitations' => ['present', 'list', 'max:50'],
            'limitations.*' => ['required', 'string'],
            ...ReportedChecks::RULES,
        ]);

        if ($validator->fails()) {
            return null;
        }

        $report = $validator->validated();

        return new self(
            $report['objective'], $report['summary'], new ReportedChecks($report['verification']), $report['limitations'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'objective' => $this->objective,
            'summary' => $this->summary,
            'verification' => $this->checks->checks,
            'limitations' => $this->limitations,
        ];
    }
}
