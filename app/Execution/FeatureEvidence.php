<?php

namespace App\Execution;

use App\Enums\FeatureDelivery;
use App\Enums\StrategyOutcome;
use App\OpenCode\InvocationConclusion;
use App\OpenCode\InvocationOutcome;
use App\Workspaces\PreparedWorkspace;

/**
 * Everything one {@see ImplementFeature} execution has established so far, and
 * the result it amounts to wherever it ends.
 *
 * Kept apart, in the result as here: what Git, GitHub and the runtime were
 * observed to say, what the engineer reported and what the reviewer reported;
 * and whether a commit was accepted from whether it was delivered. Agents' own
 * words are in the diagnostics only, which no caller is served. Everything else
 * is written here.
 */
final class FeatureEvidence
{
    public ?Candidate $baseline = null;

    /** @var array<int, FeatureRevision> Oldest first. */
    public array $revisions = [];

    /** The checkout as it was when its commit was accepted. */
    public ?Candidate $accepted = null;

    public ?Candidate $beforeDelivery = null;

    public ?InvocationOutcome $delivery = null;

    public ?Candidate $afterDelivery = null;

    public function __construct(
        private readonly ImplementFeaturePolicy $policy,
        private readonly PreparedWorkspace $workspace,
    ) {}

    /** How many corrections were begun. */
    public function corrections(): int
    {
        return max(0, count($this->revisions) - 1);
    }

    /** @return array<int, string|null> The native sessions used so far. */
    public function sessions(): array
    {
        return array_map(
            fn (InvocationOutcome $outcome): ?string => $outcome->submission?->sessionId,
            array_values(array_filter(array_merge(...array_map(
                fn (FeatureRevision $revision): array => [$revision->engineered, $revision->reviewed], $this->revisions,
            )))),
        );
    }

    public function remote(): ?RemoteDelivery
    {
        return $this->accepted === null || $this->delivery?->publication === null
            ? null
            : RemoteDelivery::of($this->delivery->publication, $this->workspace->workspace, $this->accepted);
    }

    /** Whether anything may still be happening because of an invocation, or nobody knows what did. */
    public static function uncertain(InvocationOutcome $outcome): bool
    {
        return $outcome->mayStillBeRunning()
            || $outcome->requiresAdministrativeResolution()
            || $outcome->submission?->uncertain() === true;
    }

    /** @param  string|null  $detail  A slug of the Factory's own that says more to an administrator. */
    public function conclude(StrategyOutcome $outcome, string $reason, string $summary, ?string $detail = null): StrategyResult
    {
        // The last one that was seen. A correction that never got that far is
        // in the diagnostics, and takes nothing away from what came before it.
        $shown = array_find(array_reverse($this->revisions), fn (FeatureRevision $revision): bool => $revision->candidate !== null);

        return new StrategyResult(
            outcome: $outcome,
            summary: $summary,
            terminationReason: $reason,
            acceptanceEvidence: array_filter([
                'observed' => $shown === null ? null : $this->observed($shown),
                'reported_by_engineer' => $shown?->report === null ? null : [
                    'objective' => $shown->report->objective,
                    'checks' => $shown->report->checks->counts(),
                    'limitations' => count($shown->report->limitations),
                ],
                'reported_by_reviewer' => $shown?->review === null ? null : [
                    'verdict' => $shown->review->verdict,
                    'checks' => $shown->review->checks->counts(),
                    'findings' => $this->findings($shown->review),
                    'unresolved_requirements' => count($shown->review->unresolved),
                ],
                'corrections' => ['allowed' => $this->policy->maximumCorrections, 'made' => $this->corrections()],
                'reviews' => $this->reviews(),
                'delivery' => $this->delivered($outcome),
            ], fn (mixed $value): bool => $value !== null),
            deliverables: $this->deliverables($outcome, $shown),
            limitations: $this->limitations($shown),
            unresolvedRequirements: $this->unresolved($outcome, $shown),
            diagnostics: array_filter([
                'detail' => $detail,
                'baseline' => $this->baseline?->toArray(),
                'revisions' => array_map(fn (FeatureRevision $revision): array => [
                    'role' => $revision->role,
                    'engineering' => $this->kept($revision->engineered, $revision->report),
                    'candidate' => $revision->candidate?->toArray(),
                    'review' => $this->kept($revision->reviewed, $revision->review),
                    'after_review' => $revision->afterReview?->toArray(),
                ], $this->revisions),
                'delivery' => $this->beforeDelivery === null ? null : [
                    'before' => $this->beforeDelivery->toArray(),
                    'invocation_id' => $this->delivery?->invocationId,
                    'session_id' => $this->delivery?->submission?->sessionId,
                    'failure' => $this->delivery?->failure,
                    'publication' => $this->delivery?->publication?->toArray(),
                    'after' => $this->afterDelivery?->toArray(),
                ],
            ], fn (mixed $value): bool => $value !== null),
        );
    }

    /** @return array<string, mixed> */
    private function observed(FeatureRevision $revision): array
    {
        $candidate = $revision->candidate;

        return [
            'source_commit' => $candidate->source,
            'candidate_commit' => $candidate->commit,
            'on_working_branch' => $candidate->branch === $candidate->expectedBranch,
            'descends_from_source' => $candidate->descendsFromSource,
            'commits' => $candidate->commits,
            'files_changed' => $candidate->filesChanged,
            'uncommitted_changes' => $candidate->uncommitted,
            'problems' => $candidate->problems($this->baseline),
            'unchanged_by_review' => $revision->afterReview?->matches($candidate),
        ];
    }

    /**
     * Every review there was and the commit it was about, so that a verdict is
     * never taken for one on another revision.
     *
     * @return array<int, array<string, mixed>>
     */
    private function reviews(): array
    {
        return array_map(fn (FeatureRevision $revision): array => [
            'commit' => $revision->candidate->commit,
            'verdict' => $revision->review->verdict,
            'findings' => $this->findings($revision->review),
        ], array_values(array_filter($this->revisions, fn (FeatureRevision $revision): bool => $revision->review !== null)));
    }

    /** @return array<string, int> */
    private function findings(ReviewReport $review): array
    {
        return [
            'blocking' => $review->count(ReviewReport::BLOCKING), 'minor' => $review->count(ReviewReport::MINOR),
        ];
    }

    /** @return array<string, mixed> */
    private function delivered(StrategyOutcome $outcome): array
    {
        $remote = $this->remote();

        return [
            'required' => $this->policy->delivery->value,
            'outcome' => match (true) {
                $this->policy->delivery !== FeatureDelivery::PullRequest => 'not_required',
                $this->delivery === null => 'not_attempted',
                $outcome === StrategyOutcome::Completed => 'delivered',
                self::uncertain($this->delivery), $remote?->state === RemoteDelivery::NOT_VERIFIED => 'not_established',
                default => 'not_delivered',
            },
        ] + ($this->delivery === null ? [] : [
            'candidate_unchanged' => $this->afterDelivery?->matches($this->accepted),
        ]) + ($remote?->describe() ?? []);
    }

    /** @return array<int, array<string, mixed>> */
    private function deliverables(StrategyOutcome $outcome, ?FeatureRevision $shown): array
    {
        $candidate = $this->accepted ?? $shown?->candidate;

        if ($candidate === null || $candidate->problems($this->baseline) !== []) {
            return [];
        }

        $deliverables = [[
            'type' => 'local_candidate',
            'branch' => $candidate->expectedBranch,
            'commit' => $candidate->commit,
            'accepted' => $this->accepted !== null,
            'published' => $this->published(),
        ]];

        $pullRequest = $this->delivery?->publication?->after?->pullRequest;

        if ($outcome === StrategyOutcome::Completed && $pullRequest !== null) {
            $deliverables[] = [
                'type' => 'pull_request',
                'number' => $pullRequest->number,
                'url' => $pullRequest->url,
                'branch' => $candidate->expectedBranch,
                'commit' => $pullRequest->commit,
            ];
        }

        return $deliverables;
    }

    /** Whether the accepted commit is on GitHub, or null when that is not established. */
    private function published(): ?bool
    {
        if ($this->delivery === null) {
            return false;
        }

        $holds = $this->accepted === null ? null : $this->remote()?->holds($this->accepted);

        return match (true) {
            $holds === true => true,
            // What is not there yet may still arrive.
            self::uncertain($this->delivery) => null,
            // No account of GitHub means that no credential was delivered.
            $this->delivery->publication === null => false,
            default => $holds,
        };
    }

    /** @return array<int, string> */
    private function unresolved(StrategyOutcome $outcome, ?FeatureRevision $shown): array
    {
        $named = count($shown->review->unresolved ?? []);

        return match (true) {
            $outcome === StrategyOutcome::Completed => [],
            $this->accepted !== null => ['The accepted implementation is not established to be in an open pull request.'],
            $named > 0 => [sprintf('The reviewer named %d unresolved requirements, which are recorded for an administrator.', $named)],
            default => ['The requested change has no accepted implementation.'],
        };
    }

    /**
     * What a reader should know, in the Factory's words and never an agent's.
     *
     * @return array<int, string>
     */
    private function limitations(?FeatureRevision $shown): array
    {
        $reports = array_filter([$shown?->report?->checks, $shown?->review?->checks]);
        $count = fn (string $outcome): int => array_sum(array_map(
            fn (ReportedChecks $checks): int => $checks->count($outcome), $reports,
        ));
        $named = count($shown->report->limitations ?? []);
        $remote = $this->remote()?->state;

        return array_keys(array_filter([
            'The candidate exists only in the Factory\'s own workspace. Nothing was published.' => $shown?->candidate->commits > 0 && $this->delivery === null,
            'GitHub holds something for this work that is not what was accepted. It was left as it is.' => $remote === RemoteDelivery::INCORRECT,
            'Only part of the delivery is on GitHub, or none of it. It was left as it is.' => $remote === RemoteDelivery::INCOMPLETE,
            'What GitHub holds for this work is not established.' => $remote === RemoteDelivery::NOT_VERIFIED,
            'What GitHub holds was established once, after the publishing agent had stopped.' => $remote === RemoteDelivery::AS_ACCEPTED,
            'A later correction was begun, and what it left in the checkout is not established.' => $shown !== null && $shown !== last($this->revisions),
            'The verdict is an AI reviewer\'s judgement and not a proof that the change is correct.' => $shown?->review !== null,
            sprintf('%d checks were reported as not run.', $count(ReportedChecks::NOT_RUN)) => $count(ReportedChecks::NOT_RUN) > 0,
            sprintf('%d checks were reported as already failing without the change.', $count(ReportedChecks::ALREADY_FAILING)) => $count(ReportedChecks::ALREADY_FAILING) > 0,
            sprintf('The engineering agent named %d limitations, which are recorded for an administrator.', $named) => $named > 0,
            'The checkout already had uncommitted changes when the work began. What is in those files was not examined.' => $this->baseline?->uncommitted > 0,
        ]));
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
}
