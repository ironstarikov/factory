<?php

namespace App\Execution;

use App\Enums\FeatureDelivery;
use App\Enums\StrategyOutcome;
use App\Models\FactoryRequest;
use App\OpenCode\ConclusionRetrieval;
use App\OpenCode\InvocationConclusion;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\OpenCodeException;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\WorkspaceException;

/**
 * Implements one requested change, has it reviewed, and delivers what was
 * accepted if the administrator asks for that.
 *
 * Engineer, reviewer, delivery. A rejection somebody can act on may be
 * corrected, as often as {@see ImplementFeaturePolicy} allows, and what comes of
 * it is inspected and reviewed from the beginning like any other work. Every
 * invocation has a session of its own, and only the last one may publish.
 *
 * What is accepted is one commit, and what is delivered is that commit or the
 * objective is not completed. Nothing is tried again or taken back, here or on
 * GitHub, and what was done stays where it is however this ends.
 */
class ImplementFeature implements Strategy
{
    private const INSTRUCTIONS = 'strategies/implement-feature';

    private readonly ImplementFeaturePolicy $policy;

    /** @throws StrategyExecutionRefused When its configuration is not usable, which is before anything is claimed. */
    public function __construct(private readonly CandidateInspection $inspection)
    {
        $this->policy = ImplementFeaturePolicy::configured();
    }

    public function execute(FactoryRequest $request, PreparedWorkspace $workspace, StrategyExecution $execution): StrategyResult
    {
        $evidence = new FeatureEvidence($this->policy, $workspace);
        $role = 'engineering';
        $prompt = $this->instructions($role, $request, $workspace);

        // Whether both will fit is known now, and a change nobody can be asked
        // to review is not worth making.
        if (! $this->fit($prompt, $this->instructions('review', $request, $workspace, ['candidate' => $workspace->workspace->commit]))) {
            return $evidence->conclude(
                StrategyOutcome::Failed, 'request_too_large',
                'The request and its context are larger than the Factory gives an engineering agent. Nothing was begun.',
            );
        }

        try {
            $evidence->baseline = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $evidence);
        }

        if (! $evidence->baseline->isSource()) {
            return $evidence->conclude(
                StrategyOutcome::Failed, 'workspace_not_as_prepared',
                'The checkout was no longer at the commit and branch it was prepared on. Nothing was begun.',
            );
        }

        while (true) {
            $rejected = last($evidence->revisions) ?: null;
            $ended = $this->engineer($role, $prompt, $workspace, $execution, $evidence, $rejected)
                ?? $this->review($request, $workspace, $execution, $evidence, $rejected);

            if ($ended !== null) {
                return $ended;
            }

            if ($evidence->accepted !== null) {
                return $this->deliver($request, $workspace, $execution, $evidence);
            }

            // What is left is a usable review that requires changes, of a
            // candidate that was just seen to be as it was reviewed.
            $ended = $this->refuseCorrection($evidence);

            if ($ended !== null) {
                return $ended;
            }

            $role = 'correction';
            $rejected = last($evidence->revisions);
            $earlier = $this->earlierReview($rejected);
            $prompt = $this->instructions($role, $request, $workspace, [
                'candidate' => $rejected->candidate->commit,
                'objections' => $this->json($rejected->review->objections()),
                'report' => $this->json($rejected->report->toArray()),
            ]);

            if (! $this->fit($prompt, $this->instructions('review', $request, $workspace, [
                'candidate' => $rejected->candidate->commit, 'earlier' => $earlier,
            ]))) {
                return $evidence->conclude(
                    StrategyOutcome::Unsuccessful, 'correction_too_large',
                    'The review requires changes, and the request with its findings is larger than the Factory gives an engineering agent.',
                );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Engineering and correction
    |--------------------------------------------------------------------------
    */

    /** @return StrategyResult|null Null when there is a candidate its engineer vouches for. */
    private function engineer(
        string $role,
        string $prompt,
        PreparedWorkspace $workspace,
        StrategyExecution $execution,
        FeatureEvidence $evidence,
        ?FeatureRevision $rejected,
    ): ?StrategyResult {
        try {
            $engineered = $this->invoke($execution, 'engineering', $prompt);
        } catch (StrategyConstraintReached $reached) {
            return $this->constrained($reached, $evidence);
        } catch (OpenCodeException $e) {
            return $this->refused($e, $role, $evidence);
        }

        $evidence->revisions[] = $revision = new FeatureRevision($role, $engineered);
        $report = $revision->report = $engineered->conclusion?->content === null
            ? null
            : EngineeringReport::from($engineered->conclusion->content);

        if (FeatureEvidence::uncertain($engineered)) {
            return $this->unresolved($role, $evidence);
        }

        // What it left, whatever it says it left.
        try {
            $candidate = $revision->candidate = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $evidence);
        }

        if (! $this->performed($engineered)) {
            return $this->notPerformed($engineered, $role, $evidence);
        }

        return match (true) {
            $candidate->problems($evidence->baseline) !== [] => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_not_valid',
                'The engineering work did not leave a valid candidate on the working branch, so it was not reviewed.',
            ),
            $candidate->commit === $rejected?->candidate->commit => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_not_corrected',
                'The correction left the candidate that was rejected, so it was not reviewed again.',
            ),
            $report === null => $this->withoutConclusion($engineered, $role, $evidence),
            $report->objective !== EngineeringReport::ACHIEVED => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'objective_not_achieved',
                'The engineering agent reported that the objective was not fully achieved, so its work was not reviewed.',
            ),
            $report->checks->count(ReportedChecks::FAILED) > 0 => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'verification_failed',
                'The engineering agent reported verification that failed, so its work was not reviewed.',
            ),
            default => null,
        };
    }

    /** @return StrategyResult|null Null when the rejection that was just made may be corrected. */
    private function refuseCorrection(FeatureEvidence $evidence): ?StrategyResult
    {
        return match (true) {
            ! last($evidence->revisions)->review->actionable() => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'review_requires_changes',
                'The independent review rejected the candidate without a finding that a correction could address.',
            ),
            $this->policy->maximumCorrections === 0 => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'review_requires_changes',
                'The independent review found that the candidate has to be changed before it can be accepted.',
            ),
            $evidence->corrections() >= $this->policy->maximumCorrections => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'correction_limit_reached',
                'The independent review still required changes after every correction that is allowed.',
            ),
            default => null,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Review
    |--------------------------------------------------------------------------
    */

    /**
     * A review in a new session, by somebody who is not told what the engineer said.
     *
     * @return StrategyResult|null Null when it accepted the candidate, which the evidence then says, or requires changes to it.
     */
    private function review(
        FactoryRequest $request,
        PreparedWorkspace $workspace,
        StrategyExecution $execution,
        FeatureEvidence $evidence,
        ?FeatureRevision $rejected,
    ): ?StrategyResult {
        $revision = last($evidence->revisions);
        $candidate = $revision->candidate;
        $sessions = $evidence->sessions();

        try {
            $reviewed = $this->invoke($execution, 'review', $this->instructions('review', $request, $workspace, [
                'candidate' => $candidate->commit,
                'earlier' => $rejected === null ? '' : $this->earlierReview($rejected),
            ]));
        } catch (StrategyConstraintReached $reached) {
            return $this->constrained($reached, $evidence);
        } catch (OpenCodeException $e) {
            return $this->refused($e, 'review', $evidence);
        }

        $revision->reviewed = $reviewed;
        $review = $revision->review = $reviewed->conclusion?->content === null
            ? null
            : ReviewReport::from($reviewed->conclusion->content);

        if (FeatureEvidence::uncertain($reviewed)) {
            return $this->unresolved('review', $evidence);
        }

        // Asked before the verdict is: a verdict about something that has
        // changed since is about nothing.
        try {
            $revision->afterReview = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $evidence);
        }

        if (! $revision->afterReview->matches($candidate)) {
            return $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_changed_during_review',
                'The candidate was changed while it was being reviewed, so the review does not apply to it.',
            );
        }

        if (! $this->performed($reviewed)) {
            return $this->notPerformed($reviewed, 'review', $evidence);
        }

        if ($reviewed->submission?->continued !== false || in_array($reviewed->submission->sessionId, $sessions, true)) {
            return $evidence->conclude(
                StrategyOutcome::Failed, 'review_not_independent',
                'The review was not performed in a session of its own, so it is not an independent one.',
            );
        }

        return $review === null
            ? $this->withoutConclusion($reviewed, 'review', $evidence)
            : $this->judge($revision, $evidence);
    }

    private function judge(FeatureRevision $revision, FeatureEvidence $evidence): ?StrategyResult
    {
        $review = $revision->review;

        if ($review->commit !== $revision->candidate->commit || $review->contradictsItself()) {
            return $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'review_conclusion_not_usable',
                'The review\'s conclusion contradicts itself or is about another commit, so it accepts nothing.',
            );
        }

        if ($review->verdict === ReviewReport::CHANGES_REQUIRED) {
            return null;
        }

        if ($review->verdict !== ReviewReport::ACCEPTED) {
            return $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'review_inconclusive',
                'The independent review could not establish whether the candidate is acceptable.',
            );
        }

        // A check that passed is believed of an invocation in which the
        // runtime recorded some command succeeding, and not otherwise.
        $supported = fn (ReportedChecks $checks, InvocationOutcome $outcome): bool => $checks->count(ReportedChecks::PASSED) > 0
            && (int) $outcome->conclusion?->commandsSucceeded > 0;

        if (! $supported($revision->report->checks, $revision->engineered) && ! $supported($review->checks, $revision->reviewed)) {
            return $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'verification_not_established',
                'The review accepted the candidate, and no verification that supports it was established.',
            );
        }

        $evidence->accepted = $revision->afterReview;

        return null;
    }

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    */

    /** What was accepted stays accepted however this goes. Only the objective depends on it. */
    private function deliver(
        FactoryRequest $request,
        PreparedWorkspace $workspace,
        StrategyExecution $execution,
        FeatureEvidence $evidence,
    ): StrategyResult {
        $accepted = $evidence->accepted;

        if ($this->policy->delivery !== FeatureDelivery::PullRequest) {
            return $evidence->conclude(
                StrategyOutcome::Completed, 'candidate_accepted',
                'The change was implemented, committed locally and accepted by an independent review. It has not been published.',
            );
        }

        try {
            $evidence->beforeDelivery = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $evidence);
        }

        if (! $evidence->beforeDelivery->matches($accepted)) {
            return $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_changed_before_delivery',
                'The checkout was no longer as it was accepted, so nothing was published.',
            );
        }

        try {
            $delivered = $evidence->delivery = $this->invoke(
                $execution, 'engineering',
                $this->instructions('delivery', $request, $workspace, ['candidate' => $accepted->commit]),
                publish: true,
            );
        } catch (StrategyConstraintReached $reached) {
            return $this->constrained($reached, $evidence);
        } catch (OpenCodeException $e) {
            return $this->refused($e, 'delivery', $evidence);
        }

        if (FeatureEvidence::uncertain($delivered)) {
            return $this->unresolved('delivery', $evidence);
        }

        try {
            $evidence->afterDelivery = $this->inspection->inspect($workspace);
        } catch (WorkspaceException $e) {
            return $this->notInspected($e, $evidence);
        }

        if (! $this->performed($delivered)) {
            return $this->notPerformed($delivered, 'delivery', $evidence);
        }

        if (! $evidence->afterDelivery->matches($accepted)) {
            return $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'candidate_changed_during_delivery',
                'The change was accepted, and the checkout was changed while it was being published.',
            );
        }

        return match ($evidence->remote()?->state) {
            RemoteDelivery::AS_ACCEPTED => $evidence->conclude(
                StrategyOutcome::Completed, 'candidate_delivered',
                'The change was implemented, accepted by an independent review and is in an open pull request at the accepted commit.',
            ),
            RemoteDelivery::INCOMPLETE => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'delivery_incomplete',
                'The change was accepted, and GitHub does not hold all of what delivering it takes.',
            ),
            RemoteDelivery::INCORRECT => $evidence->conclude(
                StrategyOutcome::Unsuccessful, 'delivery_incorrect',
                'The change was accepted, and what GitHub holds for it is not what was accepted.',
            ),
            default => $evidence->conclude(
                StrategyOutcome::Failed, 'delivery_not_verified',
                'The change was accepted, and what was published could not be established.',
            ),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Invocations
    |--------------------------------------------------------------------------
    */

    /** Always a new session. Permission to publish is for the one that delivers, which is asked for no conclusion. */
    private function invoke(StrategyExecution $execution, string $role, string $prompt, bool $publish = false): InvocationOutcome
    {
        $selection = (array) config('factory.strategy.implement_feature.'.$role);

        return $execution->invoke(
            (string) ($selection['agent'] ?? ''), $prompt, $selection['model'] ?? null, publish: $publish, conclude: ! $publish,
        );
    }

    /**
     * The version-controlled instructions, with the request in them as it was submitted.
     *
     * Everything is put in at once, so nothing in a request or a finding is ever
     * itself taken for a place to put something.
     *
     * @param  array{candidate?: string, earlier?: string, objections?: string, report?: string}  $with
     */
    private function instructions(string $role, FactoryRequest $request, PreparedWorkspace $prepared, array $with = []): string
    {
        $workspace = $prepared->workspace;
        $context = $request->originalContext();
        $submitted = "<original-request>\n".$request->originalRequest()."\n</original-request>\n\n".($context === []
            ? 'No context was submitted with it.'
            : "<original-context>\n".$this->json($context)."\n</original-context>");

        return strtr($this->template($role), [
            '{{request}}' => $submitted,
            '{{repository}}' => (string) $request->repository?->name,
            '{{folder}}' => $prepared->containerWorkspaceFolder,
            '{{branch}}' => $workspace->branch,
            '{{reference}}' => $workspace->reference,
            '{{source}}' => $workspace->commit,
            '{{candidate}}' => $with['candidate'] ?? '',
            '{{earlier}}' => $with['earlier'] ?? '',
            '{{objections}}' => $with['objections'] ?? '',
            '{{report}}' => $with['report'] ?? '',
            '{{opening}}' => ConclusionRetrieval::OPENING,
            '{{closing}}' => ConclusionRetrieval::CLOSING,
            '{{maximum}}' => (string) ConclusionRetrieval::MAXIMUM_BYTES,
        ]);
    }

    /** What the next reviewer is told about the revision before the one it reviews. */
    private function earlierReview(FeatureRevision $rejected): string
    {
        return strtr($this->template('earlier-review'), [
            '{{candidate}}' => $rejected->candidate->commit,
            '{{objections}}' => $this->json($rejected->review->objections()),
        ]);
    }

    private function template(string $name): string
    {
        return (string) file_get_contents(resource_path(self::INSTRUCTIONS.'/'.$name.'.md'));
    }

    /** @param  array<array-key, mixed>  $value */
    private function json(array $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    private function fit(string ...$prompts): bool
    {
        return max(array_map(strlen(...), $prompts)) <= (int) config('factory.opencode.invocation.max_prompt_bytes');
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

    private function constrained(StrategyConstraintReached $reached, FeatureEvidence $evidence): StrategyResult
    {
        return $evidence->conclude(
            StrategyOutcome::Unsuccessful, $reached->reason,
            $evidence->accepted === null
                ? 'The strategy reached a limit on its execution before it had an accepted candidate.'
                : 'The change was accepted, and the strategy reached a limit on its execution before it was delivered.',
        );
    }

    private function refused(OpenCodeException $exception, string $role, FeatureEvidence $evidence): StrategyResult
    {
        report($exception);

        return $evidence->conclude(
            StrategyOutcome::Failed, $role.'_not_begun',
            sprintf('The %s invocation was refused before it began.', $role), $exception->type,
        );
    }

    private function unresolved(string $role, FeatureEvidence $evidence): StrategyResult
    {
        return $evidence->conclude(
            StrategyOutcome::Interrupted, StrategyConstraintReached::UNRESOLVED,
            sprintf('It is not established that the %s work has ended, or what it did.', $role),
        );
    }

    private function notPerformed(InvocationOutcome $outcome, string $role, FeatureEvidence $evidence): StrategyResult
    {
        return match (true) {
            $outcome->failure === StrategyConstraintReached::DURATION => $evidence->conclude(
                StrategyOutcome::Unsuccessful, StrategyConstraintReached::DURATION,
                sprintf('Too little of the execution was left for the %s work to begin.', $role),
            ),
            $outcome->supervised?->deadlineExpired() === true => $evidence->conclude(
                StrategyOutcome::Unsuccessful, $role.'_deadline_reached',
                sprintf('The %s work did not finish in the time it had and was stopped.', $role),
            ),
            default => $evidence->conclude(
                StrategyOutcome::Failed, $role.'_invocation_failed',
                sprintf('The %s invocation did not complete successfully.', $role), $outcome->failure,
            ),
        };
    }

    private function withoutConclusion(InvocationOutcome $outcome, string $role, FeatureEvidence $evidence): StrategyResult
    {
        $because = $outcome->conclusion?->unavailable ?? InvocationConclusion::MALFORMED;

        return $evidence->conclude(
            $because === InvocationConclusion::NOT_READ ? StrategyOutcome::Failed : StrategyOutcome::Unsuccessful,
            $role.'_conclusion_unavailable',
            sprintf('The %s work ended without a conclusion the Factory can rely on.', $role), $because,
        );
    }

    private function notInspected(WorkspaceException $exception, FeatureEvidence $evidence): StrategyResult
    {
        report($exception);

        return $evidence->conclude(
            StrategyOutcome::Failed, 'candidate_not_inspected',
            'What is in the checkout could not be established.', $exception->type,
        );
    }
}
