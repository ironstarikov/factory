<?php

namespace Tests\Feature\Execution;

use App\Enums\EngineeringInvocationState;
use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Execution\StrategyExecution;
use App\Execution\StrategyExecutor;
use App\Execution\StrategyResolver;
use App\GitHub\PullRequest;
use App\Jobs\ExecuteFactoryRequest;
use App\Models\FactoryRequest;
use App\OpenCode\EngineeringOperation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\ExecutionOutcome;
use App\OpenCode\InterruptionOutcome;
use App\OpenCode\InvocationConclusion;
use App\OpenCode\InvocationOutcome;
use App\OpenCode\OpenCodeException;
use App\OpenCode\PromptSubmission;
use App\OpenCode\Publication;
use App\OpenCode\PublishingGrant;
use App\OpenCode\RemoteWork;
use App\OpenCode\ServerShutdown;
use App\OpenCode\SupervisedExecution;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Concerns\InspectsCandidates;
use Tests\Concerns\InspectsTheDatabaseQueue;
use Tests\Concerns\PreparesInvocationEvidence;
use Tests\Concerns\PreparesWorkspacesForExecution;
use Tests\Doubles\ScriptedEngineering;
use Tests\TestCase;

/**
 * Implementing a feature: what is asked of whom, what it takes to accept what
 * comes back, and what it takes to say that it was delivered.
 *
 * The agents are scripted, and so is GitHub. Their work is real commits in a
 * real checkout, and the executor, the limits, the evidence and the inspection
 * are the real ones.
 */
class ImplementFeatureTest extends TestCase
{
    use InspectsCandidates, InspectsTheDatabaseQueue, PreparesInvocationEvidence, PreparesWorkspacesForExecution, RefreshDatabase;

    private const REQUEST = "Export invoices as CSV.\n\nKeep {{candidate}} and \"quotes\" — exactly.";

    private const REJECTION = [
        'verdict' => 'changes_required',
        'findings' => [
            ['severity' => 'blocking', 'location' => 'app.txt:1', 'problem' => 'canary-problem {{candidate}}', 'action' => 'canary-action'],
            ['severity' => 'minor', 'location' => null, 'problem' => 'canary-minor', 'action' => 'canary-later'],
        ],
        'unresolved_requirements' => ['canary-missing'],
    ];

    private ScriptedEngineering $engineering;

    private string $checkout;

    /** What the engineer does to the checkout. */
    private Closure $work;

    /** What the reviewer does to it, which should be nothing. */
    private Closure $duringReview;

    /** What the publishing agent does to it, which should be nothing. */
    private Closure $duringDelivery;

    /** What GitHub holds afterwards, or null when it does not answer. @var Closure(string): ?RemoteWork */
    private Closure $remote;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareExecutionWorkspaces();
        $this->prepareEvidence();
        $this->workspaces->source = function (string $path, string $branch): string {
            $this->checkout = $path;

            return $this->createCheckout($path, $branch);
        };
        $this->work = fn () => $this->commitChange($this->checkout, 'work '.count($this->engineering->asked));
        $this->duringReview = fn () => null;
        $this->duringDelivery = fn () => null;
        $this->remote = fn (string $commit) => new RemoteWork($commit, $this->pullRequest($commit));

        Process::preventStrayProcesses();
        Process::fake(["'docker' *" => fn ($process) => $this->inspectOnHost($process->command, $this->checkout)]);

        config()->set('factory.strategy.implement_feature.mode', 'local');
        $this->agents();
    }

    protected function tearDown(): void
    {
        $this->discardEvidence();
        $this->discardExecutionWorkspaces();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Acceptance
    |--------------------------------------------------------------------------
    */

    public function test_a_reviewed_change_is_taken_from_the_queue_to_an_accepted_local_candidate(): void
    {
        $request = $this->qualifiedRequest();
        $payload = $request->getRawOriginal('payload');

        ExecuteFactoryRequest::dispatch($request->id);
        $this->workTheQueue();

        $request->refresh();
        $commit = $this->candidateCommit();
        $result = $request->strategy_result;
        $this->assertSame(FactoryRequestStatus::Completed, $request->status, json_encode($result));
        $this->assertSame('candidate_accepted', $result['termination_reason']);
        $this->assertSame([
            'observed' => [
                'source_commit' => $request->source_commit, 'candidate_commit' => $commit, 'on_working_branch' => true,
                'descends_from_source' => true, 'commits' => 1, 'files_changed' => 1, 'uncommitted_changes' => 0,
                'problems' => [], 'unchanged_by_review' => true,
            ],
            'reported_by_engineer' => [
                'objective' => 'achieved',
                'checks' => ['passed' => 1, 'failed' => 0, 'already_failing' => 0, 'not_run' => 1],
                'limitations' => 1,
            ],
            'reported_by_reviewer' => [
                'verdict' => 'accepted',
                'checks' => ['passed' => 1, 'failed' => 0, 'already_failing' => 0, 'not_run' => 0],
                'findings' => ['blocking' => 0, 'minor' => 1],
                'unresolved_requirements' => 0,
            ],
            'corrections' => ['allowed' => 1, 'made' => 0],
            'reviews' => [['commit' => $commit, 'verdict' => 'accepted', 'findings' => ['blocking' => 0, 'minor' => 1]]],
            'delivery' => ['required' => 'local', 'outcome' => 'not_required'],
        ], $result['acceptance_evidence']);
        $this->assertSame([[
            'type' => 'local_candidate', 'branch' => $request->workingBranch(), 'commit' => $commit,
            'accepted' => true, 'published' => false,
        ]], $result['deliverables']);
        $this->assertContains('1 checks were reported as not run.', $result['limitations']);
        $this->assertSame([], $result['unresolved_requirements']);

        // Both are recorded as this execution's, and paid for by it.
        $this->assertCount(2, $result['engineering_invocation_ids']);
        $this->assertSame(2, $request->engineeringInvocations()->where('strategy_execution_id', $request->strategy_execution_id)->count());
        $this->assertSame('0.2', $request->strategy_resources['expenditure']['estimated']['value']);
        $this->assertSame($payload, $request->getRawOriginal('payload'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_both_agents_are_given_the_request_as_it_was_submitted_and_neither_may_publish(): void
    {
        config()->set([
            'factory.strategy.implement_feature.engineering' => ['agent' => 'builder', 'model' => 'sim/strong'],
            'factory.strategy.implement_feature.review' => ['agent' => 'critic', 'model' => null],
        ]);

        $request = $this->executed();

        [$engineering, $review] = $this->engineering->asked;
        $this->assertSame(['builder', 'sim/strong'], [$engineering['agent'], $engineering['model']]);
        $this->assertSame(['critic', null], [$review['agent'], $review['model']]);

        foreach ([$engineering, $review] as $asked) {
            $this->assertFalse($asked['publish']);
            $this->assertNull($asked['sessionId']);
            $this->assertTrue($asked['conclude']);
            $this->assertStringContainsString("<original-request>\n".self::REQUEST."\n</original-request>", $asked['prompt']);
            $this->assertSame(1, preg_match('/<original-context>\n(.*)\n<\/original-context>/s', $asked['prompt'], $context));
            $this->assertSame($request->originalContext(), json_decode($context[1], true));
            $this->assertStringContainsString($request->source_commit, $asked['prompt']);
            $this->assertStringContainsString($request->workingBranch(), $asked['prompt']);
            $this->assertStringNotContainsString($this->executionWorkspaceRoot, $asked['prompt']);
            // Nothing was left to fill in, other than what the request itself says.
            $this->assertSame(1, substr_count($asked['prompt'], '{{'));
        }

        $this->assertStringContainsString($this->candidateCommit(), $review['prompt']);
        // What the engineer concluded is not the reviewer's to lean on.
        $this->assertStringNotContainsString('canary-engineer', $review['prompt']);
    }

    /*
    |--------------------------------------------------------------------------
    | The candidate
    |--------------------------------------------------------------------------
    */

    /** Each of them while the engineer reports having committed everything. */
    #[DataProvider('workThatLeavesNoCandidate')]
    public function test_a_claimed_candidate_that_is_not_there_is_not_reviewed(Closure $work, string $problem): void
    {
        $this->work = $work->bindTo($this, self::class);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', 'candidate_not_valid', invocations: 1);
        $this->assertContains($problem, $request->strategy_result['acceptance_evidence']['observed']['problems']);
        $this->assertSame([], $request->strategy_result['deliverables']);
        $this->assertDirectoryExists($this->checkout);
    }

    public static function workThatLeavesNoCandidate(): array
    {
        return [
            'nothing committed' => [function () {}, 'nothing_committed'],
            'left uncommitted' => [function () {
                $this->commitChange($this->checkout);
                file_put_contents($this->checkout.'/app.txt', 'more');
            }, 'uncommitted_changes'],
            'committed elsewhere' => [function () {
                $this->inGit($this->checkout, 'checkout', '-q', '-b', 'mine');
                $this->commitChange($this->checkout);
            }, 'not_on_the_working_branch'],
        ];
    }

    #[DataProvider('interferingReviews')]
    public function test_a_candidate_changed_during_its_review_is_not_accepted(Closure $change): void
    {
        $this->duringReview = $change->bindTo($this, self::class);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', 'candidate_changed_during_review', invocations: 2);
        $this->assertFalse($request->strategy_result['acceptance_evidence']['observed']['unchanged_by_review']);
        $this->assertSame('accepted', $request->strategy_result['acceptance_evidence']['reported_by_reviewer']['verdict']);
        $this->assertFalse($request->strategy_result['deliverables'][0]['accepted']);
    }

    public static function interferingReviews(): array
    {
        return [
            'a commit' => [fn () => $this->commitChange($this->checkout, 'fixed it')],
            'an edit' => [fn () => file_put_contents($this->checkout.'/app.txt', 'fixed it')],
        ];
    }

    public function test_a_checkout_that_is_not_as_it_was_prepared_is_not_worked_on(): void
    {
        $request = $this->preparedRequest();
        $this->commitChange($this->checkout);

        $request = $this->executed($request);

        $this->assertEnded($request, 'failed', 'workspace_not_as_prepared', invocations: 0);
    }

    public function test_a_checkout_that_cannot_be_inspected_afterwards_is_an_operational_failure(): void
    {
        Exceptions::fake();
        $this->work = fn () => exec('rm -rf '.escapeshellarg($this->checkout.'/.git'));

        $this->assertEnded($this->executed(), 'failed', 'candidate_not_inspected', invocations: 1);
    }

    /*
    |--------------------------------------------------------------------------
    | Conclusions
    |--------------------------------------------------------------------------
    */

    /** @param  array<string, mixed>|string  $conclusion */
    #[DataProvider('engineeringConclusions')]
    public function test_work_its_own_engineer_does_not_vouch_for_is_not_reviewed(array|string $conclusion, string $outcome, string $reason): void
    {
        $this->agents(engineer: $conclusion);

        $request = $this->executed();

        $this->assertEnded($request, $outcome, $reason, invocations: 1);
        // The work is still there to be looked at.
        $this->assertSame($this->candidateCommit(), $request->strategy_result['deliverables'][0]['commit']);
        $this->assertFalse($request->strategy_result['deliverables'][0]['accepted']);
    }

    public static function engineeringConclusions(): array
    {
        return [
            'none' => [InvocationConclusion::MISSING, 'unsuccessful', 'engineering_conclusion_unavailable'],
            'two' => [InvocationConclusion::AMBIGUOUS, 'unsuccessful', 'engineering_conclusion_unavailable'],
            'one nobody could read' => [InvocationConclusion::NOT_READ, 'failed', 'engineering_conclusion_unavailable'],
            'no objective' => [['objective' => null], 'unsuccessful', 'engineering_conclusion_unavailable'],
            'an objective that is not one' => [['objective' => 'done'], 'unsuccessful', 'engineering_conclusion_unavailable'],
            'checks without an outcome' => [['verification' => [['check' => 'tests']]], 'unsuccessful', 'engineering_conclusion_unavailable'],
            'partly achieved' => [['objective' => 'partially_achieved'], 'unsuccessful', 'objective_not_achieved'],
            'a failed check' => [
                ['verification' => [['check' => 'tests', 'outcome' => 'failed', 'detail' => 'One fails.']]], 'unsuccessful', 'verification_failed',
            ],
        ];
    }

    /** @param  array<string, mixed>|string  $conclusion */
    #[DataProvider('reviewConclusions')]
    public function test_only_an_unambiguous_acceptance_of_this_candidate_accepts_it(array|string $conclusion, string $outcome, string $reason): void
    {
        $this->agents(reviewer: $conclusion);

        $request = $this->executed();

        $this->assertEnded($request, $outcome, $reason, invocations: 2);
        $this->assertFalse($request->strategy_result['deliverables'][0]['accepted']);
        $this->assertNotSame([], $request->strategy_result['unresolved_requirements']);
    }

    public static function reviewConclusions(): array
    {
        $blocking = [['severity' => 'blocking', 'location' => 'app.txt:1', 'problem' => 'It loses data.', 'action' => 'Keep it.']];

        return [
            // Something failed, and nobody said what to do about it.
            'changes required for nothing in particular' => [
                ['verdict' => 'changes_required', 'verification' => [['check' => 'tests', 'outcome' => 'failed']]], 'unsuccessful', 'review_requires_changes',
            ],
            'inconclusive' => [['verdict' => 'inconclusive'], 'unsuccessful', 'review_inconclusive'],
            'none' => [InvocationConclusion::MISSING, 'unsuccessful', 'review_conclusion_unavailable'],
            'from somebody else' => [InvocationConclusion::NOT_ATTRIBUTABLE, 'unsuccessful', 'review_conclusion_unavailable'],
            'one nobody could read' => [InvocationConclusion::NOT_READ, 'failed', 'review_conclusion_unavailable'],
            'a verdict that is not one' => [['verdict' => 'accepted with changes'], 'unsuccessful', 'review_conclusion_unavailable'],
            'no evidence' => [['evidence' => []], 'unsuccessful', 'review_conclusion_unavailable'],
            'of another commit' => [['candidate_commit' => str_repeat('a', 40)], 'unsuccessful', 'review_conclusion_not_usable'],
            'accepted with a defect' => [['findings' => $blocking], 'unsuccessful', 'review_conclusion_not_usable'],
            'accepted with something missing' => [['unresolved_requirements' => ['The header row.']], 'unsuccessful', 'review_conclusion_not_usable'],
            'accepted with a failed check' => [
                ['verification' => [['check' => 'tests', 'outcome' => 'failed']]], 'unsuccessful', 'review_conclusion_not_usable',
            ],
            'rejected for no reason' => [['verdict' => 'changes_required', 'findings' => []], 'unsuccessful', 'review_conclusion_not_usable'],
        ];
    }

    public function test_checks_said_to_pass_where_no_command_succeeded_support_nothing(): void
    {
        $this->agents(commands: 0);

        $this->assertEnded($this->executed(), 'unsuccessful', 'verification_not_established', invocations: 2);
    }

    public function test_a_review_in_the_engineers_own_session_is_not_an_independent_one(): void
    {
        $this->agents(reviewOutcome: ['session' => 'ses_1']);

        $this->assertEnded($this->executed(), 'failed', 'review_not_independent', invocations: 2);
    }

    /*
    |--------------------------------------------------------------------------
    | Correction
    |--------------------------------------------------------------------------
    */

    public function test_a_rejected_candidate_is_corrected_and_reviewed_again_as_a_whole(): void
    {
        $this->agents(reviewer: self::REJECTION, then: [4 => []]);

        $request = $this->executed();

        $this->assertEnded($request, 'completed', 'candidate_accepted', invocations: 4);
        [$first, $second] = [$this->inGit($this->checkout, 'rev-parse', 'HEAD~1'), $this->candidateCommit()];
        $evidence = $request->strategy_result['acceptance_evidence'];
        $this->assertSame(['allowed' => 1, 'made' => 1], $evidence['corrections']);
        $this->assertSame([[$first, 'changes_required'], [$second, 'accepted']], array_map(
            fn (array $review): array => [$review['commit'], $review['verdict']], $evidence['reviews'],
        ));
        $this->assertSame([$second, 2], [$evidence['observed']['candidate_commit'], $evidence['observed']['commits']]);
        $this->assertSame([$second, true], [
            $request->strategy_result['deliverables'][0]['commit'], $request->strategy_result['deliverables'][0]['accepted'],
        ]);
        $this->assertSame([], $request->strategy_result['unresolved_requirements']);

        // Nobody continues a session, and nobody may publish.
        $this->assertSame([null, null, null, null], array_column($this->engineering->asked, 'sessionId'));
        $this->assertSame([false, false, false, false], array_column($this->engineering->asked, 'publish'));

        [, , $correction, $review] = array_column($this->engineering->asked, 'prompt');

        foreach ([self::REQUEST, $request->source_commit, $first, 'canary-problem {{candidate}}', 'canary-action', 'canary-missing', 'canary-engineer-summary'] as $given) {
            $this->assertStringContainsString($given, $correction);
        }

        // It is asked about everything since the source, and told what was found before.
        $this->assertStringContainsString("git diff {$request->source_commit} {$second}", $review);
        $this->assertStringContainsString('canary-problem {{candidate}}', $review);
        $this->assertStringContainsString($first, $review);
        $this->assertStringNotContainsString('canary-engineer', $review);
        $this->assertStringNotContainsString('canary-minor', $correction.$review);
        $this->assertStringNotContainsString('earlier-findings', $this->engineering->asked[1]['prompt']);
    }

    #[DataProvider('correctionAllowances')]
    public function test_a_candidate_that_keeps_being_rejected_is_corrected_as_often_as_is_allowed(
        int|string $allowed, int $made, string $reason,
    ): void {
        config()->set('factory.strategy.implement_feature.maximum_corrections', $allowed);
        $this->agents(reviewer: self::REJECTION);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', $reason, invocations: 2 + 2 * $made);
        $this->assertSame(['allowed' => (int) $allowed, 'made' => $made], $request->strategy_result['acceptance_evidence']['corrections']);
        $this->assertCount($made + 1, $request->strategy_result['acceptance_evidence']['reviews']);
        $this->assertSame([$this->candidateCommit(), false], [
            $request->strategy_result['deliverables'][0]['commit'], $request->strategy_result['deliverables'][0]['accepted'],
        ]);
    }

    public static function correctionAllowances(): array
    {
        return [
            'never' => ['0', 0, 'review_requires_changes'],
            'once' => [1, 1, 'correction_limit_reached'],
            'twice' => ['2', 2, 'correction_limit_reached'],
        ];
    }

    /** @param  array<string, mixed>  $turn */
    #[DataProvider('correctionsThatComeToNothing')]
    public function test_a_correction_that_cannot_be_relied_on_is_not_reviewed_and_loses_nothing(
        Closure $work, array $turn, string $outcome, string $reason,
    ): void {
        $this->work = function () use ($work): void {
            count($this->engineering->asked) === 1
                ? $this->commitChange($this->checkout)
                : $work->bindTo($this, self::class)();
        };
        $this->agents(reviewer: self::REJECTION, then: [3 => $turn]);

        $request = $this->executed();

        $this->assertEnded($request, $outcome, $reason, invocations: 3);
        $evidence = $request->strategy_result['acceptance_evidence'];
        $this->assertSame(['allowed' => 1, 'made' => 1], $evidence['corrections']);
        $this->assertSame('changes_required', $evidence['reviews'][0]['verdict']);
        $this->assertSame('canary-problem {{candidate}}', $request->strategy_result['diagnostics']['revisions'][0]['review']['report']['findings'][0]['problem']);
        $this->assertNotContains(true, array_column($request->strategy_result['deliverables'], 'accepted'));
    }

    public static function correctionsThatComeToNothing(): array
    {
        $commit = fn () => $this->commitChange($this->checkout, 'corrected');

        return [
            'nothing was corrected' => [function () {}, [], 'unsuccessful', 'candidate_not_corrected'],
            'it was left uncommitted' => [
                fn () => file_put_contents($this->checkout.'/app.txt', 'more'), [], 'unsuccessful', 'candidate_not_valid',
            ],
            'it reports a failed check' => [
                $commit, ['conclusion' => ['verification' => [['check' => 'tests', 'outcome' => 'failed']]]], 'unsuccessful', 'verification_failed',
            ],
            'it reports nothing' => [
                $commit, ['conclusion' => InvocationConclusion::MISSING], 'unsuccessful', 'correction_conclusion_unavailable',
            ],
            'it failed' => [$commit, ['state' => ExecutionOutcome::FAILED], 'failed', 'correction_invocation_failed'],
            'nobody knows what it did' => [
                $commit, ['submission' => PromptSubmission::UNCERTAIN], 'interrupted', 'engineering_unresolved',
            ],
        ];
    }

    public function test_an_acceptance_of_the_earlier_revision_does_not_accept_the_corrected_one(): void
    {
        $this->agents(reviewer: self::REJECTION, then: [4 => ['conclusion' => fn () => [
            'candidate_commit' => $this->inGit($this->checkout, 'rev-parse', 'HEAD~1'),
        ]]]);

        $this->assertEnded($this->executed(), 'unsuccessful', 'review_conclusion_not_usable', invocations: 4);
    }

    public function test_a_second_review_in_any_earlier_session_is_not_an_independent_one(): void
    {
        $this->agents(reviewer: self::REJECTION, then: [4 => ['session' => 'ses_2']]);

        $this->assertEnded($this->executed(), 'failed', 'review_not_independent', invocations: 4);
    }

    public function test_findings_too_large_to_be_passed_on_end_it_with_the_review_kept(): void
    {
        config()->set('factory.opencode.invocation.max_prompt_bytes', 12000);
        $this->agents(reviewer: ['unresolved_requirements' => [str_repeat('x', 9000)]] + self::REJECTION);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', 'correction_too_large', invocations: 2);
        $this->assertSame('changes_required', $request->strategy_result['acceptance_evidence']['reported_by_reviewer']['verdict']);
    }

    /** @param  array<string, mixed>  $limits */
    #[DataProvider('limitsDuringCorrection')]
    public function test_a_limit_that_prevents_a_correction_or_its_review_keeps_what_was_established(
        array $limits, string $reason, int $invocations, ?string $verdict,
    ): void {
        config()->set($limits);
        $this->agents(reviewer: self::REJECTION);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', $reason, invocations: $invocations);
        $evidence = $request->strategy_result['acceptance_evidence'];
        $this->assertSame($this->candidateCommit(), $evidence['observed']['candidate_commit']);
        // The verdict on the first revision is not shown as one on the second.
        $this->assertSame($verdict, $evidence['reported_by_reviewer']['verdict'] ?? null);
        $this->assertCount(1, $evidence['reviews']);
        $this->assertFalse($request->strategy_result['deliverables'][0]['accepted']);
    }

    public static function limitsDuringCorrection(): array
    {
        $invocations = 'factory.strategy.limits.maximum_invocations';
        $expenditure = 'factory.strategy.limits.expenditure_threshold';

        return [
            'no invocation for the correction' => [[$invocations => 2], 'invocation_limit_reached', 2, 'changes_required'],
            'no money for the correction' => [[$expenditure => '0.2'], 'expenditure_threshold_reached', 2, 'changes_required'],
            'no invocation for the second review' => [[$invocations => 3], 'invocation_limit_reached', 3, null],
            'no money for the second review' => [[$expenditure => '0.3'], 'expenditure_threshold_reached', 3, null],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    */

    public function test_a_corrected_change_is_taken_from_the_queue_to_a_verified_pull_request(): void
    {
        config()->set([
            'factory.intake.token' => 'test-token',
            'factory.strategy.implement_feature.mode' => 'pull_request',
            'factory.strategy.implement_feature.engineering' => ['agent' => 'builder', 'model' => 'sim/modest'],
        ]);
        $this->agents(reviewer: self::REJECTION, then: [4 => []]);
        $request = $this->qualifiedRequest();

        ExecuteFactoryRequest::dispatch($request->id);
        $this->workTheQueue();

        $request->refresh();
        $commit = $this->candidateCommit();
        $this->assertEnded($request, 'completed', 'candidate_delivered', invocations: 5);
        $this->assertSame(0, DB::table('failed_jobs')->count());

        // Permission comes with the last invocation, and after the acceptance.
        $this->assertSame([false, false, false, false, true], array_column($this->engineering->asked, 'publish'));
        $delivery = last($this->engineering->asked);
        $this->assertSame(['builder', 'sim/modest', null], [$delivery['agent'], $delivery['model'], $delivery['sessionId']]);
        $this->assertStringContainsString($commit, $delivery['prompt']);

        foreach (['Export invoices', 'canary', '{{', $this->executionWorkspaceRoot] as $unnecessary) {
            $this->assertStringNotContainsString($unnecessary, $delivery['prompt']);
        }

        $response = $this->getJson("/api/factory-requests/{$request->id}", ['Authorization' => 'Bearer test-token'])->assertOk();
        $url = 'https://github.com/'.$request->repository->name.'/pull/7';
        $this->assertSame([
            'required' => 'pull_request', 'outcome' => 'delivered', 'candidate_unchanged' => true,
            'remote_state' => 'as_accepted', 'problems' => [], 'branch' => $request->workingBranch(), 'commit' => $commit,
            'pull_request' => ['number' => 7, 'url' => $url, 'state' => 'open', 'commit' => $commit],
        ], $response->json('strategy_result.acceptance_evidence.delivery'));
        $this->assertSame([
            ['type' => 'local_candidate', 'branch' => $request->workingBranch(), 'commit' => $commit, 'accepted' => true, 'published' => true],
            ['type' => 'pull_request', 'number' => 7, 'url' => $url, 'branch' => $request->workingBranch(), 'commit' => $commit],
        ], $response->json('strategy_result.deliverables'));

        foreach (['canary', 'ses_', 'vscode', $this->executionWorkspaceRoot] as $internal) {
            $this->assertStringNotContainsString($internal, $response->getContent());
        }
    }

    /** @param  array<int, string>  $problems */
    #[DataProvider('remotesThatAreNotWhatWasAccepted')]
    public function test_only_the_accepted_commit_in_an_open_pull_request_is_a_delivery(
        Closure $remote, string $reason, string $state, array $problems, bool $published,
    ): void {
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $this->remote = $remote->bindTo($this, self::class);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', $reason, invocations: 3);
        $delivery = $request->strategy_result['acceptance_evidence']['delivery'];
        $this->assertSame(['not_delivered', $state, $problems], [$delivery['outcome'], $delivery['remote_state'], $delivery['problems']]);
        // What was accepted still is, and is all that is offered.
        $this->assertCount(1, $request->strategy_result['deliverables']);
        $this->assertSame([$this->candidateCommit(), true, $published], [
            $request->strategy_result['deliverables'][0]['commit'],
            $request->strategy_result['deliverables'][0]['accepted'],
            $request->strategy_result['deliverables'][0]['published'],
        ]);
        $this->assertNotSame([], $request->strategy_result['unresolved_requirements']);
        $this->assertSame('main', $request->strategy_result['diagnostics']['delivery']['publication']['base']);
    }

    public static function remotesThatAreNotWhatWasAccepted(): array
    {
        $other = str_repeat('a', 40);

        return [
            'nothing was published' => [
                fn () => new RemoteWork, 'delivery_incomplete', 'incomplete', ['branch_not_published', 'pull_request_missing'], false,
            ],
            'a branch and no pull request' => [
                fn (string $commit) => new RemoteWork($commit), 'delivery_incomplete', 'incomplete', ['pull_request_missing'], true,
            ],
            'the branch is at another commit' => [
                fn (string $commit) => new RemoteWork($other, $this->pullRequest($commit)),
                'delivery_incorrect', 'incorrect', ['branch_at_another_commit'], false,
            ],
            'the pull request is at another commit' => [
                fn (string $commit) => new RemoteWork($commit, $this->pullRequest($other)),
                'delivery_incorrect', 'incorrect', ['pull_request_at_another_commit'], true,
            ],
            'the pull request is to another branch' => [
                fn (string $commit) => new RemoteWork($commit, $this->pullRequest($commit, base: 'canary-base')),
                'delivery_incorrect', 'incorrect', ['pull_request_to_another_branch'], true,
            ],
            'the pull request was closed' => [
                fn (string $commit) => new RemoteWork($commit, $this->pullRequest($commit, state: 'closed')),
                'delivery_incorrect', 'incorrect', ['pull_request_not_open'], true,
            ],
            'the pull request was merged' => [
                fn (string $commit) => new RemoteWork($commit, $this->pullRequest($commit, state: 'merged')),
                'delivery_incorrect', 'incorrect', ['pull_request_not_open'], true,
            ],
        ];
    }

    public function test_a_remote_that_could_not_be_asked_is_neither_a_delivery_nor_a_failed_one(): void
    {
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $this->remote = fn () => null;

        $request = $this->executed();

        $this->assertEnded($request, 'failed', 'delivery_not_verified', invocations: 3);
        $this->assertSame([
            'required' => 'pull_request', 'outcome' => 'not_established', 'candidate_unchanged' => true,
            'remote_state' => 'not_verified', 'problems' => [],
        ], $request->strategy_result['acceptance_evidence']['delivery']);
        $this->assertNull($request->strategy_result['deliverables'][0]['published']);
        $this->assertTrue($request->strategy_result['deliverables'][0]['accepted']);
    }

    public function test_a_candidate_changed_while_it_was_published_is_not_delivered_even_if_the_right_one_was(): void
    {
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $this->duringDelivery = fn () => $this->commitChange($this->checkout, 'one more thing');

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', 'candidate_changed_during_delivery', invocations: 3);
        $delivery = $request->strategy_result['acceptance_evidence']['delivery'];
        $this->assertSame(['not_delivered', false, 'as_accepted'], [
            $delivery['outcome'], $delivery['candidate_unchanged'], $delivery['remote_state'],
        ]);
        // The commit that was accepted, and not the one that followed it.
        $this->assertSame($this->inGit($this->checkout, 'rev-parse', 'HEAD~1'), $request->strategy_result['deliverables'][0]['commit']);
    }

    public function test_a_candidate_that_changed_after_its_acceptance_is_not_published(): void
    {
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $inspections = 0;
        Process::fake(["'docker' *" => function ($process) use (&$inspections) {
            // The fourth looks at it immediately before it would be delivered.
            if (++$inspections === 4) {
                $this->commitChange($this->checkout, 'somebody else');
            }

            return $this->inspectOnHost($process->command, $this->checkout);
        }]);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', 'candidate_changed_before_delivery', invocations: 2);
        $this->assertSame('not_attempted', $request->strategy_result['acceptance_evidence']['delivery']['outcome']);
        $this->assertTrue($request->strategy_result['deliverables'][0]['accepted']);
    }

    /** @param  array<string, mixed>  $ending */
    #[DataProvider('deliveriesThatDidNotEndWell')]
    public function test_a_publishing_invocation_that_did_not_end_well_delivers_nothing_whatever_github_holds(
        array $ending, string $outcome, string $reason, string $delivery, int $invocations = 3,
    ): void {
        Exceptions::fake();
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $this->agents(then: [3 => $ending]);

        $request = $this->executed();

        $this->assertEnded($request, $outcome, $reason, invocations: $invocations);
        $this->assertSame($delivery, $request->strategy_result['acceptance_evidence']['delivery']['outcome']);
        $this->assertCount(1, $request->strategy_result['deliverables']);
        $this->assertTrue($request->strategy_result['deliverables'][0]['accepted']);
        $this->assertStringNotContainsString('canary-refusal', json_encode($request->strategy_result));
    }

    public static function deliveriesThatDidNotEndWell(): array
    {
        return [
            'it failed' => [['state' => ExecutionOutcome::FAILED], 'failed', 'delivery_invocation_failed', 'not_delivered'],
            'it ran out of time' => [
                ['state' => ExecutionOutcome::TIMEOUT, 'interrupted' => true], 'unsuccessful', 'delivery_deadline_reached', 'not_delivered',
            ],
            'it was not recorded' => [['recorded' => false], 'failed', 'delivery_invocation_failed', 'not_delivered'],
            'nobody knows whether it was submitted' => [
                ['submission' => PromptSubmission::UNCERTAIN], 'interrupted', 'engineering_unresolved', 'not_established',
            ],
            'its server was not confirmed stopped' => [
                ['stopped' => false], 'interrupted', 'engineering_unresolved', 'not_established',
            ],
            'it may have left the credential behind' => [
                ['residue' => Publication::RESIDUE_UNKNOWN], 'interrupted', 'engineering_unresolved', 'not_established',
            ],
            'it was refused' => [
                ['refused' => OpenCodeException::publishingNotAuthorised('canary-refusal')], 'failed', 'delivery_not_begun', 'not_attempted', 2,
            ],
        ];
    }

    /** @param  array<string, mixed>  $limits */
    #[DataProvider('limitsBeforeTheDelivery')]
    public function test_a_limit_that_prevents_the_delivery_keeps_the_acceptance(array $limits, string $reason): void
    {
        config()->set($limits + ['factory.strategy.implement_feature.mode' => 'pull_request']);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', $reason, invocations: 2);
        $this->assertSame('accepted', $request->strategy_result['acceptance_evidence']['reported_by_reviewer']['verdict']);
        $this->assertSame('not_attempted', $request->strategy_result['acceptance_evidence']['delivery']['outcome']);
        $this->assertSame([$this->candidateCommit(), true, false], [
            $request->strategy_result['deliverables'][0]['commit'],
            $request->strategy_result['deliverables'][0]['accepted'],
            $request->strategy_result['deliverables'][0]['published'],
        ]);
    }

    public static function limitsBeforeTheDelivery(): array
    {
        return [
            'invocations' => [['factory.strategy.limits.maximum_invocations' => 2], 'invocation_limit_reached'],
            'expenditure' => [['factory.strategy.limits.expenditure_threshold' => '0.2'], 'expenditure_threshold_reached'],
        ];
    }

    public function test_nothing_is_published_that_was_not_accepted(): void
    {
        config()->set('factory.strategy.implement_feature.mode', 'pull_request');
        $this->agents(reviewer: ['verdict' => 'inconclusive']);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', 'review_inconclusive', invocations: 2);
        $this->assertSame([false, false], array_column($this->engineering->asked, 'publish'));
        $this->assertSame(
            ['required' => 'pull_request', 'outcome' => 'not_attempted'], $request->strategy_result['acceptance_evidence']['delivery'],
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Failure, uncertainty and limits
    |--------------------------------------------------------------------------
    */

    /** @param  array<string, mixed>  $ending */
    #[DataProvider('endings')]
    public function test_an_invocation_that_did_not_end_well_accepts_nothing(array $ending, string $outcome, string $engineering, string $review): void
    {
        $this->agents(engineerOutcome: $ending);
        $this->assertEnded($this->executed(), $outcome, $engineering, invocations: 1);

        $this->agents(reviewOutcome: $ending);
        $request = $this->executed();
        $this->assertEnded($request, $outcome, $review, invocations: 2);
        $this->assertSame($this->candidateCommit(), $request->strategy_result['deliverables'][0]['commit']);
    }

    public static function endings(): array
    {
        return [
            'it failed' => [
                ['state' => ExecutionOutcome::FAILED], 'failed', 'engineering_invocation_failed', 'review_invocation_failed',
            ],
            'it ran out of time' => [
                ['state' => ExecutionOutcome::TIMEOUT, 'interrupted' => true], 'unsuccessful', 'engineering_deadline_reached', 'review_deadline_reached',
            ],
            'it was not recorded' => [
                ['recorded' => false], 'failed', 'engineering_invocation_failed', 'review_invocation_failed',
            ],
            'nobody knows whether it was submitted' => [
                ['submission' => PromptSubmission::UNCERTAIN], 'interrupted', 'engineering_unresolved', 'engineering_unresolved',
            ],
            'its server was not confirmed stopped' => [
                ['stopped' => false], 'interrupted', 'engineering_unresolved', 'engineering_unresolved',
            ],
        ];
    }

    /** @param  array<string, mixed>  $limits */
    #[DataProvider('limitsBeforeTheReview')]
    public function test_a_limit_that_prevents_the_review_keeps_the_candidate_unaccepted(array $limits, string $reason): void
    {
        config()->set($limits);

        $request = $this->executed();

        $this->assertEnded($request, 'unsuccessful', $reason, invocations: 1);
        $this->assertSame($this->candidateCommit(), $request->strategy_result['deliverables'][0]['commit']);
        $this->assertSame('canary-engineer-summary', $request->strategy_result['diagnostics']['revisions'][0]['engineering']['report']['summary']);
    }

    public static function limitsBeforeTheReview(): array
    {
        return [
            'invocations' => [['factory.strategy.limits.maximum_invocations' => 1], 'invocation_limit_reached'],
            'expenditure' => [['factory.strategy.limits.expenditure_threshold' => '0.1'], 'expenditure_threshold_reached'],
        ];
    }

    public function test_an_invocation_that_is_refused_keeps_what_came_before_it(): void
    {
        Exceptions::fake();
        $this->agents(reviewOutcome: ['refused' => OpenCodeException::publishingNotAuthorised('canary-refusal')]);

        $request = $this->executed();

        $this->assertEnded($request, 'failed', 'review_not_begun', invocations: 1);
        $this->assertSame($this->candidateCommit(), $request->strategy_result['deliverables'][0]['commit']);
        $this->assertStringNotContainsString('canary-refusal', json_encode($request->strategy_result));
        Exceptions::assertReported(OpenCodeException::class);
    }

    public function test_a_request_too_large_to_be_asked_for_is_refused_before_anything_is_spent(): void
    {
        config()->set('factory.opencode.invocation.max_prompt_bytes', 2000);

        $this->assertEnded($this->executed(), 'failed', 'request_too_large', invocations: 0);
    }

    /*
    |--------------------------------------------------------------------------
    | Confidentiality
    |--------------------------------------------------------------------------
    */

    public function test_what_agents_wrote_is_kept_for_an_administrator_and_not_served(): void
    {
        config()->set('factory.intake.token', 'test-token');
        config()->set('factory.strategy.implement_feature.maximum_corrections', 0);
        $this->agents(reviewer: ['verdict' => 'changes_required', 'findings' => [[
            'severity' => 'blocking', 'location' => 'canary-location', 'problem' => 'canary-problem', 'action' => 'canary-action',
        ]], 'unasked' => 'canary-unasked']);

        $request = $this->executed();

        $this->assertSame('canary-problem', $request->strategy_result['diagnostics']['revisions'][0]['review']['report']['findings'][0]['problem']);
        $this->assertStringNotContainsString('canary-unasked', json_encode($request->strategy_result));

        $response = $this->getJson("/api/factory-requests/{$request->id}", ['Authorization' => 'Bearer test-token'])->assertOk();

        $this->assertSame(1, $response->json('strategy_result.acceptance_evidence.reported_by_reviewer.findings.blocking'));
        $this->assertArrayNotHasKey('diagnostics', $response->json('strategy_result'));

        foreach (['canary', 'ses_', 'vscode', $this->executionWorkspaceRoot, ...$request->strategy_result['engineering_invocation_ids']] as $internal) {
            $this->assertStringNotContainsString($internal, $response->getContent());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function assertEnded(FactoryRequest $request, string $outcome, string $reason, int $invocations): void
    {
        $this->assertSame([$outcome, $reason], [
            $request->strategy_result['outcome'], $request->strategy_result['termination_reason'],
        ], json_encode($request->strategy_result));
        $this->assertSame($outcome, $request->status->value);
        $this->assertCount($invocations, $this->engineering->asked);
    }

    /**
     * Script both agents. Each does its work and reports well on it, except where told otherwise.
     *
     * @param  array<string, mixed>|string  $engineer  What its report says differently, or why there is none.
     * @param  array<string, mixed>|string  $reviewer
     * @param  array<string, mixed>  $engineerOutcome  How its invocation ended.
     * @param  array<string, mixed>  $reviewOutcome
     * @param  array<int, array<string, mixed>>  $then  What one invocation does differently from others of its kind, by its
     *                                                  number: how it ended, and its "conclusion". Empty for one that goes well.
     */
    private function agents(
        array|string $engineer = [],
        array|string $reviewer = [],
        array $engineerOutcome = [],
        array $reviewOutcome = [],
        int $commands = 2,
        array $then = [],
    ): void {
        $this->engineering = new ScriptedEngineering(function (int $number, FactoryRequest $request, StrategyExecution $execution) use ($engineer, $reviewer, $engineerOutcome, $reviewOutcome, $commands, $then) {
            $session = ['session' => 'ses_'.$number];

            if (last($this->engineering->asked)['publish']) {
                $accepted = $this->candidateCommit();
                ($this->duringDelivery)();

                return $this->outcome($request, $execution, null, ($then[$number] ?? []) + $session, $this->publication($request, $accepted, $then[$number] ?? []));
            }

            $engineers = $number % 2 === 1;
            ($engineers ? $this->work : $this->duringReview)();

            $different = isset($then[$number]) ? value($then[$number]['conclusion'] ?? []) : ($engineers ? $engineer : $reviewer);
            $conclusion = is_string($different)
                ? InvocationConclusion::unavailable($different, $commands)
                : InvocationConclusion::reported(array_replace($engineers ? $this->engineered() : $this->reviewed(), $different), $commands);

            return $this->outcome($request, $execution, $conclusion, ($then[$number] ?? ($engineers ? $engineerOutcome : $reviewOutcome)) + $session);
        });
        $this->app->instance(EngineeringOperation::class, $this->engineering);
    }

    /** @return array<string, mixed> */
    private function engineered(): array
    {
        return [
            'objective' => 'achieved',
            'summary' => 'canary-engineer-summary',
            'verification' => [
                ['check' => 'canary-tests', 'outcome' => 'passed', 'detail' => 'All of them.'],
                ['check' => 'canary-browser', 'outcome' => 'not_run', 'detail' => 'There is none.'],
            ],
            'limitations' => ['canary-limitation'],
        ];
    }

    /** @return array<string, mixed> */
    private function reviewed(): array
    {
        return [
            'verdict' => 'accepted',
            'candidate_commit' => is_dir($this->checkout.'/.git') ? trim((string) file_get_contents($this->checkout.'/.git/refs/heads/factory/'.basename(dirname($this->checkout)))) : '',
            'summary' => 'canary-review-summary',
            'evidence' => ['canary-evidence'],
            'verification' => [['check' => 'canary-tests', 'outcome' => 'passed']],
            'findings' => [['severity' => 'minor', 'location' => null, 'problem' => 'canary-minor', 'action' => 'canary-later']],
            'unresolved_requirements' => [],
        ];
    }

    /**
     * One invocation as it is recorded and as it is reported, at a tenth of a dollar.
     *
     * @param  array<string, mixed>  $ending
     */
    private function outcome(
        FactoryRequest $request,
        StrategyExecution $execution,
        ?InvocationConclusion $conclusion,
        array $ending,
        ?Publication $publication = null,
    ): InvocationOutcome {
        if (isset($ending['refused'])) {
            array_pop($this->engineering->asked);

            throw $ending['refused'];
        }

        $submission = $ending['submission'] ?? PromptSubmission::ACCEPTED;
        $state = $ending['state'] ?? ExecutionOutcome::COMPLETED;
        $stopped = $ending['stopped'] ?? true;
        $recorded = $ending['recorded'] ?? true;

        $this->evidenceFor($id = strtolower((string) Str::ulid()));
        $this->persistedSession(self::ROOT, null, 100_000, [
            $this->step('msg_'.substr($id, -8), 1010, 1030, 'factory-primary', 'primary', null, [
                'cost' => 0.1,
                'tokens' => ['input' => 100_000, 'output' => 0, 'reasoning' => 0, 'cache' => ['read' => 0, 'write' => 0]],
            ]),
        ], others: [0, 0, 0, 0], overrides: ['cost' => 0.1]);
        $this->reconciled([
            'id' => $id,
            'state' => EngineeringInvocationState::Resolved,
            'factory_request_id' => $request->id,
            'strategy_execution_id' => $execution->id,
            'workspace_id' => $request->workspace_id,
            'submission_outcome' => $submission,
            'shutdown_confirmed' => $stopped,
            'execution' => ['may_still_be_running' => false],
            'publishing' => $publication !== null,
            'publication' => $publication?->toArray(),
            'configuration_snapshot' => ['pricing' => [
                'currency' => 'USD', 'per_tokens' => 1_000_000,
                'models' => ['sim' => ['primary' => ['cost' => [['input' => 1, 'output' => 2]], 'supported' => true]]],
                'internal_models' => ['title' => null, 'compaction' => null],
            ]],
        ]);

        return new InvocationOutcome(
            invocationId: $id,
            factoryRequestId: $request->id,
            workspaceId: $request->workspace_id,
            state: 'resolved',
            submission: new PromptSubmission(
                workspaceId: $request->workspace_id,
                outcome: $submission,
                selection: (new ReflectionClass(EngineeringSelection::class))->newInstanceWithoutConstructor(),
                sessionId: $ending['session'],
            ),
            supervised: new SupervisedExecution(
                $request->workspace_id,
                new ExecutionOutcome($request->workspace_id, $state, $ending['session']),
                ($ending['interrupted'] ?? false)
                    ? new InterruptionOutcome($request->workspace_id, InterruptionOutcome::INTERRUPTED, $ending['session'])
                    : null,
            ),
            shutdown: $stopped ? new ServerShutdown($request->workspace_id, 'container', 1, true, true, false, false, 1) : null,
            serverStarted: true,
            publication: $publication,
            conclusion: $state === ExecutionOutcome::COMPLETED ? $conclusion : null,
            recorded: $recorded,
        );
    }

    /**
     * What is recorded about GitHub after a publishing invocation.
     *
     * @param  array<string, mixed>  $ending
     */
    private function publication(FactoryRequest $request, string $accepted, array $ending): Publication
    {
        $after = ($this->remote)($accepted);

        return new Publication(
            grant: new PublishingGrant(
                repositoryId: $request->repository_id, repository: $request->repository->name,
                cloneUrl: $request->repository->clone_url, branch: $request->workingBranch(), base: 'main',
                token: 'canary-token', before: new RemoteWork,
            ),
            after: $after,
            reported: ['push' => 'succeeded', 'pull_request' => 'succeeded'],
            residue: ['state' => $ending['residue'] ?? Publication::RESIDUE_NONE_FOUND, 'found' => [], 'unsearched' => [], 'because' => null],
            because: $after === null ? 'canary-unavailable' : null,
        );
    }

    private function pullRequest(string $commit, string $state = 'open', string $base = 'main'): PullRequest
    {
        $repository = FactoryRequest::query()->whereNotNull('strategy_execution_id')->sole()->repository->name;

        return new PullRequest(7, $state, $base, $commit, 'https://github.com/'.$repository.'/pull/7');
    }

    private function qualifiedRequest(): FactoryRequest
    {
        $request = FactoryRequest::factory()->make([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::ImplementFeature->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::ImplementFeature->value, 'reason' => 'One objective.'],
        ]);
        $request->payload = [
            'request' => self::REQUEST, 'context' => ['rates' => [1.0, 0.5], 'note' => 'é </x>', 'nested' => ['deep' => null]],
        ] + $request->payload;
        $request->save();

        return $request;
    }

    private function preparedRequest(): FactoryRequest
    {
        $request = $this->qualifiedRequest();
        app()->call([new ExecuteFactoryRequest($request->id), 'handle'], ['strategies' => new StrategyResolver(app(), [])]);

        return $request->refresh();
    }

    private function executed(?FactoryRequest $request = null): FactoryRequest
    {
        $request ??= $this->preparedRequest();
        app(StrategyExecutor::class)->execute($request);

        return $request->fresh();
    }

    private function candidateCommit(): string
    {
        return $this->inGit($this->checkout, 'rev-parse', 'HEAD');
    }
}
