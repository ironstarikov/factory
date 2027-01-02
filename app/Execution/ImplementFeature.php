<?php

namespace App\Execution;

use App\Enums\StrategyOutcome;
use App\Models\FactoryRequest;
use App\OpenCode\ConclusionRetrieval;
use App\OpenCode\InvocationConclusion;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\OpenCodeException;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Implements one requested change and has it reviewed: an engineering
 * invocation, a look at what it left in the checkout, an independent review in
 * a session of its own, and another look.
 *
 * What is accepted is a commit on the workspace's own branch. Nothing is
 * published, corrected or tried again, and what was done stays where it is
 * however this ends.
 *
 * Three kinds of evidence are kept apart in the result: what Git and the
 * runtime were observed to say, what the engineer reported and what the
 * reviewer reported. Agents' own words are in the diagnostics only, which no
 * caller is served; everything else is written here.
 */
class ImplementFeature implements Strategy
{
    private const INSTRUCTIONS = 'strategies/implement-feature';

    public function __construct(private readonly CandidateInspection $inspection) {}

    public function execute(FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution): StrategyResult
    {
        $source = $workspace->workspace->commit;
        $engineering = $this->instructions('engineering', $request, $workspace);

        // Whether both will fit is known now, and a change nobody can be asked
        // to review is not worth making.
        $longest = max(strlen($engineering), strlen($this->instructions('review', $request, $workspace, $source)));

        if ($longest > (int) config('factory.opencode.invocation.max_prompt_bytes')) {
            return $this->conclude(
                StrategyOutcome::Failed, 'request_too_large',
                'The request and its context are larger than the Factory gives an engineering agent. Nothing was begun.',
            );
        }

        try {
            $baseline = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, []);
        }

        $known = ['baseline' => $baseline];

        if (! $baseline->isSource()) {
            return $this->conclude(
                StrategyOutcome::Failed, 'workspace_not_as_prepared',
                'The checkout was no longer at the commit and branch it was prepared on. Nothing was begun.', $known,
            );
        }

        // 1. Engineering.
        try {
            $engineered = $this->invoke($execution, 'engineering', $engineering);
        } catch (StrategyConstraintReached $reached) {
            return $this->constrained($reached, $known);
        } catch (OpenCodeException $e) {
            return $this->refused($e, 'engineering', $known);
        }

        $known['engineering_outcome'] = $engineered;

        if ($this->uncertain($engineered)) {
            return $this->unresolved('engineering', $known);
        }

        // 2. What it left, whatever it says it left.
        try {
            $candidate = $known['candidate'] = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $known);
        }

        $report = $engineered->conclusion?->content === null ? null : EngineeringReport::from($engineered->conclusion->content);
        $known['engineering'] = $report;

        if (! $this->performed($engineered)) {
            return $this->notPerformed($engineered, 'engineering', $known);
        }

        if ($candidate->problems($baseline) !== []) {
            return $this->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_not_valid',
                'The engineering work did not leave a valid candidate on the working branch, so it was not reviewed.', $known,
            );
        }

        if ($report === null) {
            return $this->withoutConclusion($engineered, 'engineering', $known);
        }

        if ($report->objective !== EngineeringReport::ACHIEVED) {
            return $this->conclude(
                StrategyOutcome::Unsuccessful, 'objective_not_achieved',
                'The engineering agent reported that the objective was not fully achieved, so its work was not reviewed.', $known,
            );
        }

        if ($report->checks->count(ReportedChecks::FAILED) > 0) {
            return $this->conclude(
                StrategyOutcome::Unsuccessful, 'verification_failed',
                'The engineering agent reported verification that failed, so its work was not reviewed.', $known,
            );
        }

        // 3. A review, in a new session, by somebody who is not told the above.
        try {
            $reviewed = $this->invoke(
                $execution, 'review', $this->instructions('review', $request, $workspace, $candidate->commit),
            );
        } catch (StrategyConstraintReached $reached) {
            return $this->constrained($reached, $known);
        } catch (OpenCodeException $e) {
            return $this->refused($e, 'review', $known);
        }

        $known['review_outcome'] = $reviewed;

        if ($this->uncertain($reviewed)) {
            return $this->unresolved('review', $known);
        }

        $review = $reviewed->conclusion?->content === null ? null : ReviewReport::from($reviewed->conclusion->content);
        $known['review'] = $review;

        // 4. What it left. Asked before the verdict is: a verdict about
        //    something that has changed since is about nothing.
        try {
            $final = $known['final'] = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $known);
        }

        if (! $final->matches($candidate)) {
            return $this->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_changed_during_review',
                'The candidate was changed while it was being reviewed, so the review does not apply to it.', $known,
            );
        }

        if (! $this->performed($reviewed)) {
            return $this->notPerformed($reviewed, 'review', $known);
        }

        if ($reviewed->submission?->continued !== false
            || $reviewed->submission->sessionId === $engineered->submission?->sessionId) {
            return $this->conclude(
                StrategyOutcome::Failed, 'review_not_independent',
                'The review was not performed in a session of its own, so it is not an independent one.', $known,
            );
        }

        return $review === null
            ? $this->withoutConclusion($reviewed, 'review', $known)
            : $this->judge($review, $report, $candidate, $known);
    }

    /** @param  array<string, mixed>  $known */
    private function judge(ReviewReport $review, EngineeringReport $report, Candidate $candidate, array $known): StrategyResult
    {
        if ($review->commit !== $candidate->commit || $review->contradictsItself()) {
            return $this->conclude(
                StrategyOutcome::Unsuccessful, 'review_conclusion_not_usable',
                'The review\'s conclusion contradicts itself or is about another commit, so it accepts nothing.', $known,
            );
        }

        if ($review->verdict !== ReviewReport::ACCEPTED) {
            return $review->verdict === ReviewReport::CHANGES_REQUIRED
                ? $this->conclude(
                    StrategyOutcome::Unsuccessful, 'review_requires_changes',
                    'The independent review found that the candidate has to be changed before it can be accepted.', $known,
                )
                : $this->conclude(
                    StrategyOutcome::Unsuccessful, 'review_inconclusive',
                    'The independent review could not establish whether the candidate is acceptable.', $known,
                );
        }

        // A check that passed is believed of an invocation in which the
        // runtime recorded some command succeeding, and not otherwise.
        $supported = fn (ReportedChecks $checks, InvocationOutcome $outcome): bool => $checks->count(ReportedChecks::PASSED) > 0
            && (int) $outcome->conclusion?->commandsSucceeded > 0;

        if (! $supported($report->checks, $known['engineering_outcome']) && ! $supported($review->checks, $known['review_outcome'])) {
            return $this->conclude(
                StrategyOutcome::Unsuccessful, 'verification_not_established',
                'The review accepted the candidate, and no verification that supports it was established.', $known,
            );
        }

        return $this->conclude(
            StrategyOutcome::Completed, 'candidate_accepted',
            'The change was implemented, committed locally and accepted by an independent review. It has not been published.',
            $known,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Invocations
    |--------------------------------------------------------------------------
    */

    /** Always a new session, never with permission to publish. */
    private function invoke(StrategyExecution $execution, string $role, string $prompt): InvocationOutcome
    {
        $selection = (array) config('factory.strategy.implement_feature.'.$role);

        return $execution->invoke(
            (string) ($selection['agent'] ?? ''), $prompt, $selection['model'] ?? null, publish: false, conclude: true,
        );
    }

    /**
     * The version-controlled instructions, with the request in them as it was submitted.
     *
     * Everything is put in at once, so nothing in a request is ever itself
     * taken for a place to put something.
     */
    private function instructions(
        string $role,
        FactoryRequest $request,
        PreparedWorkspace $prepared,
        string $candidate = '',
    ): string {
        $workspace = $prepared->workspace;
        $context = $request->originalContext();
        $submitted = "<original-request>\n".$request->originalRequest()."\n</original-request>\n\n".($context === []
            ? 'No context was submitted with it.'
            : "<original-context>\n".json_encode(
                $context,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            )."\n</original-context>");

        return strtr((string) file_get_contents(resource_path(self::INSTRUCTIONS.'/'.$role.'.md')), [
            '{{request}}' => $submitted,
            '{{repository}}' => (string) $request->repository?->name,
            '{{folder}}' => $prepared->containerWorkspaceFolder,
            '{{branch}}' => $workspace->branch,
            '{{reference}}' => $workspace->reference,
            '{{source}}' => $workspace->commit,
            '{{candidate}}' => $candidate,
            '{{opening}}' => ConclusionRetrieval::OPENING,
            '{{closing}}' => ConclusionRetrieval::CLOSING,
            '{{maximum}}' => (string) ConclusionRetrieval::MAXIMUM_BYTES,
        ]);
    }

    /** Whether anything may still be happening because of it, or nobody knows what did. */
    private function uncertain(InvocationOutcome $outcome): bool
    {
        return $outcome->mayStillBeRunning()
            || $outcome->requiresAdministrativeResolution()
            || $outcome->submission?->uncertain() === true;
    }

    private function performed(InvocationOutcome $outcome): bool
    {
        return $outcome->successful() && $outcome->recorded && $outcome->failure === null;
    }

    /*
    |--------------------------------------------------------------------------
    | Ending
    |--------------------------------------------------------------------------
    */

    /** @param  array<string, mixed>  $known */
    private function constrained(StrategyConstraintReached $reached, array $known): StrategyResult
    {
        return $this->conclude(
            StrategyOutcome::Unsuccessful, $reached->reason,
            'The strategy reached a limit on its execution before it had an accepted candidate.', $known,
        );
    }

    /** @param  array<string, mixed>  $known */
    private function refused(OpenCodeException $exception, string $role, array $known): StrategyResult
    {
        report($exception);

        return $this->conclude(
            StrategyOutcome::Failed, $role.'_not_begun',
            sprintf('The %s invocation was refused before it began.', $role), $known, $exception->type,
        );
    }

    /** @param  array<string, mixed>  $known */
    private function unresolved(string $role, array $known): StrategyResult
    {
        return $this->conclude(
            StrategyOutcome::Interrupted, StrategyConstraintReached::UNRESOLVED,
            sprintf('It is not established that the %s work has ended, or what it did.', $role), $known,
        );
    }

    /** @param  array<string, mixed>  $known */
    private function notPerformed(InvocationOutcome $outcome, string $role, array $known): StrategyResult
    {
        return match (true) {
            $outcome->failure === StrategyConstraintReached::DURATION => $this->conclude(
                StrategyOutcome::Unsuccessful, StrategyConstraintReached::DURATION,
                sprintf('Too little of the execution was left for the %s work to begin.', $role), $known,
            ),
            $outcome->supervised?->deadlineExpired() === true => $this->conclude(
                StrategyOutcome::Unsuccessful, $role.'_deadline_reached',
                sprintf('The %s work did not finish in the time it had and was stopped.', $role), $known,
            ),
            default => $this->conclude(
                StrategyOutcome::Failed, $role.'_invocation_failed',
                sprintf('The %s invocation did not complete successfully.', $role), $known, $outcome->failure,
            ),
        };
    }

    /** @param  array<string, mixed>  $known */
    private function withoutConclusion(InvocationOutcome $outcome, string $role, array $known): StrategyResult
    {
        $because = $outcome->conclusion?->unavailable ?? InvocationConclusion::MALFORMED;

        return $this->conclude(
            $because === InvocationConclusion::NOT_READ ? StrategyOutcome::Failed : StrategyOutcome::Unsuccessful,
            $role.'_conclusion_unavailable',
            sprintf('The %s work ended without a conclusion the Factory can rely on.', $role), $known, $because,
        );
    }

    /** @param  array<string, mixed>  $known */
    private function notInspected(WorkspaceException $exception, array $known): StrategyResult
    {
        report($exception);

        return $this->conclude(
            StrategyOutcome::Failed, 'candidate_not_inspected',
            'What is in the checkout could not be established.', $known, $exception->type,
        );
    }

    /**
     * @param  array<string, mixed>  $known  What was established before it ended.
     * @param  string|null  $detail  A slug of the Factory's own that says more to an administrator.
     */
    private function conclude(
        StrategyOutcome $outcome,
        string $reason,
        string $summary,
        array $known = [],
        ?string $detail = null,
    ): StrategyResult {
        /** @var Candidate|null $candidate */
        $candidate = $known['candidate'] ?? null;
        /** @var EngineeringReport|null $engineering */
        $engineering = $known['engineering'] ?? null;
        /** @var ReviewReport|null $review */
        $review = $known['review'] ?? null;
        $final = $known['final'] ?? null;
        $problems = $candidate?->problems($known['baseline']) ?? [];

        return new StrategyResult(
            outcome: $outcome,
            summary: $summary,
            terminationReason: $reason,
            acceptanceEvidence: array_filter([
                'observed' => $candidate === null ? null : [
                    'source_commit' => $candidate->source,
                    'candidate_commit' => $candidate->commit,
                    'on_working_branch' => $candidate->branch === $candidate->expectedBranch,
                    'descends_from_source' => $candidate->descendsFromSource,
                    'commits' => $candidate->commits,
                    'files_changed' => $candidate->filesChanged,
                    'uncommitted_changes' => $candidate->uncommitted,
                    'problems' => $problems,
                    'unchanged_by_review' => $final?->matches($candidate),
                ],
                'reported_by_engineer' => $engineering === null ? null : [
                    'objective' => $engineering->objective,
                    'checks' => $engineering->checks->counts(),
                    'limitations' => count($engineering->limitations),
                ],
                'reported_by_reviewer' => $review === null ? null : [
                    'verdict' => $review->verdict,
                    'checks' => $review->checks->counts(),
                    'findings' => [
                        'blocking' => $review->count(ReviewReport::BLOCKING), 'minor' => $review->count(ReviewReport::MINOR),
                    ],
                    'unresolved_requirements' => count($review->unresolved),
                ],
            ]),
            deliverables: $candidate === null || $problems !== [] ? [] : [[
                'type' => 'local_candidate',
                'branch' => $candidate->expectedBranch,
                'commit' => $candidate->commit,
                'accepted' => $outcome === StrategyOutcome::Completed,
                'published' => false,
            ]],
            limitations: $this->limitations($known['baseline'] ?? null, $candidate, $engineering, $review),
            unresolvedRequirements: match (true) {
                $review !== null && $review->unresolved !== [] => [sprintf(
                    'The reviewer named %d unresolved requirements, which are recorded for an administrator.', count($review->unresolved),
                )],
                $outcome === StrategyOutcome::Completed => [],
                default => ['The requested change has no accepted implementation.'],
            },
            diagnostics: array_filter([
                'detail' => $detail,
                'baseline' => ($known['baseline'] ?? null)?->toArray(),
                'candidate' => $candidate?->toArray(),
                'after_review' => $final?->toArray(),
                'engineering' => $this->kept($known['engineering_outcome'] ?? null, $engineering),
                'review' => $this->kept($known['review_outcome'] ?? null, $review),
            ], fn (mixed $value): bool => $value !== null),
        );
    }

    /** @return array<string, mixed>|null */
    private function kept(?InvocationOutcome $outcome, EngineeringReport|ReviewReport|null $report): ?array
    {
        return $outcome === null ? null : [
            'invocation_id' => $outcome->invocationId,
            'session_id' => $outcome->submission?->sessionId,
            'conclusion' => $report !== null ? 'reported' : ($outcome->conclusion === null
                ? 'not_retrieved'
                : ($outcome->conclusion->unavailable ?? InvocationConclusion::MALFORMED)),
            'commands_succeeded' => $outcome->conclusion?->commandsSucceeded,
            'report' => $report?->toArray(),
        ];
    }

    /**
     * What a reader should know, in the Factory's words and never an agent's.
     *
     * @return array<int, string>
     */
    private function limitations(
        ?Candidate $baseline,
        ?Candidate $candidate,
        ?EngineeringReport $engineering,
        ?ReviewReport $review,
    ): array {
        $reports = array_filter([$engineering?->checks, $review?->checks]);
        $count = fn (string $outcome): int => array_sum(array_map(
            fn (ReportedChecks $checks): int => $checks->count($outcome), $reports,
        ));

        return array_keys(array_filter([
            'The candidate exists only in the Factory\'s own workspace. Nothing was published.' => $candidate !== null && $candidate->commits > 0,
            'The verdict is an AI reviewer\'s judgement and not a proof that the change is correct.' => $review !== null,
            sprintf('%d checks were reported as not run.', $count(ReportedChecks::NOT_RUN)) => $count(ReportedChecks::NOT_RUN) > 0,
            sprintf('%d checks were reported as already failing without the change.', $count(ReportedChecks::ALREADY_FAILING)) => $count(ReportedChecks::ALREADY_FAILING) > 0,
            sprintf('The engineering agent named %d limitations, which are recorded for an administrator.', count($engineering->limitations ?? [])) => ($engineering->limitations ?? []) !== [],
            'The checkout already had uncommitted changes when the work began. What is in those files was not examined.' => $baseline !== null && $baseline->uncommitted > 0,
        ]));
    }
}
