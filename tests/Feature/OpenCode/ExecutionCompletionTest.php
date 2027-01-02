<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\EffectiveConfiguration;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\ExecutionCompletion;
use App\OpenCode\ExecutionOutcome;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\PromptSubmission;
use App\OpenCode\RunningServer;
use App\OpenCode\ServerReadiness;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Establishing that an accepted engineering prompt has actually finished
 * executing — root session, descendants, background jobs and all.
 *
 * The workspace, the installed configuration, the server lifecycle, readiness,
 * the transport, the session operations and prompt submission are all real.
 * What is faked is the container and the runtime's own answers, in the shapes
 * the feasibility study measured the real 2.7.0 runtime answering in.
 *
 * **The suite's centre of gravity is the trap §18 reproduced.** A root session
 * reported `session.execution.succeeded` three times over 870 ms with three
 * descendants still working, and acting on the first would have truncated the
 * invocation and under-reported its cost by about fifty times. So the
 * scripted runtimes below are *sequences*: they go quiet, they come back,
 * descendants appear late, and a test passes only if nothing declared victory
 * at the first silence.
 *
 * Four properties these tests exist to pin down, in order of how expensive
 * getting them wrong would be:
 *
 * 1. **No single signal is completion.** Quiet at one instant is never an
 *    outcome; a settling window of consecutive quiet observations is.
 * 2. **Nothing is ever approved or answered.** Every observation is asserted
 *    to have made read-only requests and nothing else — no permission reply,
 *    no form reply, no interrupt.
 * 3. **A failure to observe is not a conclusion.** A timeout and a transport
 *    failure both leave `mayStillBeRunning()` true and neither is reported as
 *    a completion.
 * 4. **A continued session's history is not this prompt's execution.** Older
 *    descendants, older failures and older assistant messages establish
 *    nothing about the prompt just submitted.
 *
 * The real pinned executable against real servers in real containers is
 * exercised separately, by hand, and reported in the README.
 */
class ExecutionCompletionTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    /** The root session this workspace's runtime holds. */
    private const SESSION = 'ses_factory0000000000000001';

    /** Two descendants the runtime creates for native subagent delegations. */
    private const ALPHA = 'ses_factoryalpha000000000001';

    private const BETA = 'ses_factorybeta0000000000001';

    /** A descendant of a descendant: the nested delegation the study produced. */
    private const NESTED = 'ses_factorynested00000000001';

    /** The native identifier the prompt route answers with. */
    private const MESSAGE = 'msg_user0000000000000000001';

    /** The runtime's own clock, as the scripted answers report it. */
    private const PROMPTED_AT = 1760000002;

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->approveConfiguration();
        $this->provideEngineeringCredentials();
        $this->fakeDownload($archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        app(OpenCodeInstallation::class)->install($this->prepared);
        app(OpenCodeConfiguration::class)->configure($this->prepared);

        config()->set('factory.opencode.readiness.timeout', 3);

        // Short enough to run in a suite, long enough that the settling window
        // still spans many separate observations — which is the property, not
        // the duration.
        config()->set('factory.opencode.completion.settling', 200);
        config()->set('factory.opencode.completion.poll_interval', 10);
        config()->set('factory.opencode.completion.timeout', 5);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Ordinary completion
    |--------------------------------------------------------------------------
    */

    public function test_it_completes_an_ordinary_single_agent_invocation(): void
    {
        $outcome = $this->await();

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->complete());
        $this->assertTrue($outcome->successful());
        $this->assertTrue($outcome->executed);
        $this->assertFalse($outcome->mayStillBeRunning());
        $this->assertSame([self::SESSION], $outcome->sessionIds);
        $this->assertSame([], $outcome->descendants);
        $this->assertSame([], $outcome->failures);
        $this->assertGreaterThanOrEqual(200, $outcome->settledMs);
        $this->assertGreaterThanOrEqual(2, count($outcome->observations));
    }

    public function test_completion_composes_four_native_signals_and_nothing_else(): void
    {
        $this->await();

        $paths = array_unique(array_map(
            fn (array $request) => $request['path'],
            array_filter($this->transportRequests(), fn (array $r) => $r['method'] === 'GET'),
        ));

        foreach ([
            '/api/session',
            '/api/session/active',
            '/api/experimental/job',
            '/api/permission/request',
            '/api/session/'.self::SESSION.'/form',
        ] as $route) {
            $this->assertContains($route, $paths, sprintf('completion never read "%s"', $route));
        }
    }

    public function test_it_never_writes_anything_while_observing(): void
    {
        $this->await([
            '/api/permission/request' => $this->answer([$this->permission()]),
        ]);

        foreach ($this->transportRequests() as $request) {
            $this->assertSame('GET', $request['method'], sprintf(
                'observing made a %s request to %s; completion detection is read-only and approves nothing',
                $request['method'],
                $request['path'],
            ));
        }
    }

    public function test_a_single_look_never_reports_completion(): void
    {
        $running = $this->started($this->runtime());

        $outcome = app(ExecutionCompletion::class)->look($this->prepared, $running, self::SESSION);

        $this->assertSame(ExecutionOutcome::EXECUTING, $outcome->state);
        $this->assertFalse($outcome->complete());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertStringContainsString('settling window', (string) $outcome->reason);
        $this->assertCount(1, $outcome->observations);
    }

    /*
    |--------------------------------------------------------------------------
    | Descendants
    |--------------------------------------------------------------------------
    */

    public function test_it_waits_for_two_parallel_subagents(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant(self::ALPHA),
                $this->descendant(self::BETA),
            ]),
            '/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true], self::ALPHA => [], self::BETA => []]),
                $this->answer([self::ALPHA => [], self::BETA => []]),
                $this->answer([]),
            ],
            '/api/experimental/job' => [
                $this->answer([$this->job(self::ALPHA), $this->job(self::BETA)]),
                $this->answer([$this->job(self::ALPHA), $this->job(self::BETA, status: 'completed')]),
                $this->answer([$this->job(self::ALPHA, status: 'completed'), $this->job(self::BETA, status: 'completed')]),
            ],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
        ]);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA, self::BETA], $outcome->descendants);
        $this->assertSame(2, $outcome->descendantCount());

        // The first observations saw work; completion was not declared on them.
        $this->assertFalse($outcome->observations[0]->quiet());
        $this->assertTrue($outcome->observations[count($outcome->observations) - 1]->quiet());
    }

    public function test_it_waits_for_a_nested_subagent_discovered_under_a_descendant(): void
    {
        $outcome = $this->await([
            '/api/session' => [
                $this->answer([$this->sessionObject(), $this->descendant(self::BETA)]),
                $this->answer([
                    $this->sessionObject(),
                    $this->descendant(self::BETA),
                    // Created by the runtime at the parent's location, with
                    // beta — not the root — as its parent.
                    $this->descendant(self::NESTED, parent: self::BETA),
                ]),
            ],
            '/api/session/active' => [
                $this->answer([self::BETA => []]),
                $this->answer([self::NESTED => []]),
                $this->answer([]),
            ],
            '/api/experimental/job' => [
                $this->answer([$this->job(self::BETA)]),
                $this->answer([$this->job(self::BETA), $this->job(self::NESTED, parent: self::BETA)]),
                $this->answer([
                    $this->job(self::BETA, status: 'completed'),
                    $this->job(self::NESTED, parent: self::BETA, status: 'completed'),
                ]),
            ],
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
            '/api/session/'.self::NESTED.'/form' => $this->answer([]),
        ]);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertContains(self::NESTED, $outcome->descendants);
        $this->assertContains(self::BETA, $outcome->descendants);
    }

    public function test_it_rechecks_descendant_discovery_and_restarts_settling_when_the_tree_grows(): void
    {
        $outcome = $this->await([
            // Quiet from the first observation — and then a descendant the
            // earlier observations knew nothing about.
            '/api/session' => [
                $this->answer([$this->sessionObject()]),
                $this->answer([$this->sessionObject()]),
                $this->answer([$this->sessionObject(), $this->descendant(self::ALPHA)]),
            ],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
        ]);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA], $outcome->descendants);

        $discovered = array_values(array_filter(
            $outcome->observations,
            fn ($observation) => $observation->expanded(),
        ));

        $this->assertCount(1, $discovered);
        $this->assertSame([self::ALPHA], $discovered[0]->discovered);
        // Quiet before the discovery cannot have satisfied the window, because
        // the discovery restarted it.
        $this->assertGreaterThanOrEqual(200, $outcome->settledMs);
        $this->assertLessThan($outcome->elapsedMs, $outcome->settledMs);
    }

    /*
    |--------------------------------------------------------------------------
    | The premature completion trap, reproduced
    |--------------------------------------------------------------------------
    */

    public function test_it_does_not_complete_on_a_root_success_that_is_followed_by_more_work(): void
    {
        // The §18 trace: the root reports success with descendants still
        // running, is woken by a background result, reports success again, is
        // woken again, and only then is actually done.
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant(self::ALPHA),
                $this->descendant(self::BETA),
            ]),
            '/api/session/active' => [
                // "execution.succeeded" for the root: nothing of the root is
                // running at this instant.
                $this->answer([]),
                // …and three descendants were working all along.
                $this->answer([self::ALPHA => [], self::BETA => []]),
                // The root, woken by a background result.
                $this->answer([self::SESSION => []]),
                $this->answer([]),
                $this->answer([self::SESSION => []]),
                $this->answer([]),
            ],
            '/api/experimental/job' => [
                $this->answer([$this->job(self::ALPHA), $this->job(self::BETA)]),
                $this->answer([$this->job(self::ALPHA), $this->job(self::BETA)]),
                $this->answer([$this->job(self::ALPHA, status: 'completed'), $this->job(self::BETA, status: 'completed')]),
            ],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
        ]);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());

        // At the first observation the active map reported **nothing
        // running** — the root's own `execution.succeeded` instant. An
        // observer that read that one signal would have stopped there,
        // truncated this invocation and never seen the descendants. The
        // composite did not, because the job route still named outstanding
        // work for the tree.
        $this->assertSame([], $outcome->observations[0]->running);
        $this->assertFalse($outcome->observations[0]->quiet());
        $this->assertNotSame([], $outcome->observations[0]->jobs);

        // …and the root really did come back afterwards, twice, exactly as the
        // study's trace records.
        $woken = array_values(array_filter(
            $outcome->observations,
            fn ($observation) => in_array(self::SESSION, $observation->running, true),
        ));

        $this->assertGreaterThanOrEqual(2, count($woken), 'the root waking after its own success was never observed');
        $this->assertSame([self::ALPHA, self::BETA], $outcome->descendants);
    }

    /*
    |--------------------------------------------------------------------------
    | Failures
    |--------------------------------------------------------------------------
    */

    public function test_a_failed_root_execution_completes_with_the_failure_preserved(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(['outcome' => 'failed', 'time' => ['created' => 1760000000, 'updated' => 1760000009]]),
            ]),
        ]);

        $this->assertSame(ExecutionOutcome::FAILED, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->complete());
        $this->assertFalse($outcome->successful());
        $this->assertFalse($outcome->mayStillBeRunning());
        $this->assertCount(1, $outcome->failures);
        $this->assertStringContainsString(self::SESSION, $outcome->failures[0]);
        $this->assertStringContainsString('failed', $outcome->failures[0]);
    }

    public function test_a_failed_descendant_is_preserved_with_its_native_identifiers(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant(self::ALPHA, overrides: ['outcome' => 'failed', 'agent' => 'factory-explorer']),
            ]),
            '/api/experimental/job' => [
                $this->answer([$this->job(self::ALPHA)]),
                $this->answer([$this->job(self::ALPHA, status: 'failed')]),
            ],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
        ]);

        $this->assertSame(ExecutionOutcome::FAILED, $outcome->state, $outcome->summary());

        $failures = implode(' | ', $outcome->failures);

        $this->assertStringContainsString(self::ALPHA, $failures);
        $this->assertStringContainsString('factory-explorer', $failures);
        $this->assertStringContainsString('background job', $failures);
        $this->assertStringContainsString('failed', $failures);
    }

    /*
    |--------------------------------------------------------------------------
    | Waiting for a human
    |--------------------------------------------------------------------------
    */

    public function test_a_pending_permission_request_prevents_a_successful_completion(): void
    {
        $outcome = $this->await([
            // Measured: a session awaiting a permission reports itself running
            // indefinitely, so this is the signal that separates waiting from
            // working.
            '/api/session/active' => $this->answer([self::SESSION => []]),
            '/api/permission/request' => $this->answer([$this->permission()]),
        ]);

        $this->assertSame(ExecutionOutcome::BLOCKED, $outcome->state, $outcome->summary());
        $this->assertFalse($outcome->complete());
        $this->assertFalse($outcome->successful());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertCount(1, $outcome->blockedOn);
        $this->assertSame('per_0000000000000000000001', $outcome->blockedOn[0]->id);
        $this->assertStringContainsString('waiting for a human', $outcome->summary());
    }

    public function test_it_reads_a_pending_permission_in_the_shape_the_real_runtime_answers(): void
    {
        // Measured against the real 2.7.0 runtime: a pending permission has no
        // title at all, and what a human needs is the action and the resource.
        $outcome = $this->await([
            '/api/permission/request' => $this->answer([[
                'id' => 'per_2cad7b629001BGhigHNPvl1PvV',
                'sessionID' => self::SESSION,
                'action' => 'shell',
                'resources' => ['echo permission-experiment > EXPERIMENT_SHELL.txt'],
                'save' => ['echo *'],
                'source' => ['type' => 'tool', 'messageID' => 'msg_0003', 'id' => 'call_0001'],
            ]]),
        ]);

        $this->assertSame(ExecutionOutcome::BLOCKED, $outcome->state, $outcome->summary());
        $this->assertSame('per_2cad7b629001BGhigHNPvl1PvV', $outcome->blockedOn[0]->id);
        $this->assertSame(
            'shell: echo permission-experiment > EXPERIMENT_SHELL.txt',
            $outcome->blockedOn[0]->concerns,
        );
    }

    public function test_a_pending_form_prevents_a_successful_completion(): void
    {
        $outcome = $this->await([
            '/api/session/'.self::SESSION.'/form' => $this->answer([[
                'id' => 'frm_0000000000000000000001',
                'sessionID' => self::SESSION,
                'title' => 'Which branch should this target?',
            ]]),
        ]);

        $this->assertSame(ExecutionOutcome::BLOCKED, $outcome->state, $outcome->summary());
        $this->assertSame('form', $outcome->blockedOn[0]->kind);
    }

    public function test_a_runtime_without_the_form_route_still_completes_and_says_so(): void
    {
        $outcome = $this->await([
            '/api/session/'.self::SESSION.'/form' => ['status' => 404, 'body' => '{"_tag":"NotFound"}'],
        ]);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertNotSame([], $outcome->notes);
        $this->assertStringContainsString('pending-forms route', $outcome->notes[0]);
    }

    /*
    |--------------------------------------------------------------------------
    | Continuation
    |--------------------------------------------------------------------------
    */

    public function test_an_earlier_prompts_descendants_and_failures_are_not_this_prompts(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                // An earlier prompt's descendant: older than this prompt, not
                // running, no outstanding job — and it failed, back then.
                $this->descendant(self::ALPHA, overrides: [
                    'outcome' => 'failed',
                    'time' => ['created' => 1759000000, 'updated' => 1759000001],
                ]),
                // This prompt's own descendant.
                $this->descendant(self::BETA),
            ]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::BETA], $outcome->descendants);
        $this->assertNotContains(self::ALPHA, $outcome->sessionIds);
        $this->assertSame([], $outcome->failures);
    }

    public function test_an_old_descendant_delegated_to_again_is_waited_for(): void
    {
        $working = [$this->answer([self::ALPHA]), $this->answer([self::ALPHA]), $this->answer([])];

        $outcome = $this->await([
            '/api/session' => $this->answer([$this->sessionObject(), $this->resumed(self::ALPHA)]),
            // The root is at rest throughout. Only the old descendant works,
            // in a run it was already in when it was delegated to again.
            '/api/session/active' => $working,
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                $this->delegating(self::ALPHA), $this->userMessage(),
            ]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA], $outcome->descendants);
        $this->assertSame([self::ALPHA], $outcome->observations[0]->running);
        $this->assertSame([self::ALPHA], $outcome->observations[1]->running);
    }

    public function test_a_resumed_descendant_named_only_by_its_new_job_is_waited_for(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([$this->sessionObject(), $this->resumed(self::ALPHA)]),
            '/api/experimental/job' => [$this->answer([$this->job(self::ALPHA)]), $this->answer([])],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA], $outcome->descendants);
        $this->assertCount(1, $outcome->observations[0]->jobs);
    }

    public function test_work_a_resumed_descendant_delegated_prevents_a_premature_completion(): void
    {
        // Alpha was resumed, delegated in its turn and came to rest before
        // anybody looked, so nothing busy is anywhere in the known tree.
        // And the runtime was measured naming no job for a session at work.
        $working = $this->answer([self::NESTED]);

        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->resumed(self::ALPHA),
                $this->descendant(self::NESTED, self::ALPHA, ['time' => [
                    'created' => self::PROMPTED_AT + 9, 'updated' => self::PROMPTED_AT + 9,
                ]]),
            ]),
            '/api/session/active' => [$working, $working, $working, $this->answer([])],
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                $this->delegating(self::ALPHA), $this->userMessage(),
            ]),
            '/api/session/'.self::ALPHA.'/message' => $this->answer([]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            '/api/session/'.self::NESTED.'/form' => $this->answer([]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA, self::NESTED], $outcome->descendants);
        $this->assertSame([self::NESTED], $outcome->observations[2]->running);
    }

    public function test_a_resumed_descendants_new_child_is_this_prompts_and_its_old_one_is_not(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->resumed(self::ALPHA),
                // Created after the prompt and before alpha was delegated to:
                // the end of what alpha was doing for an earlier one.
                $this->descendant(self::BETA, self::ALPHA, ['time' => [
                    'created' => self::PROMPTED_AT + 1, 'updated' => self::PROMPTED_AT + 1,
                ]]),
                $this->descendant(self::NESTED, self::ALPHA, ['time' => [
                    'created' => self::PROMPTED_AT + 9, 'updated' => self::PROMPTED_AT + 9,
                ]]),
            ]),
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                $this->delegating(self::ALPHA), $this->userMessage(),
            ]),
            '/api/session/'.self::ALPHA.'/message' => $this->answer([]),
            '/api/session/'.self::NESTED.'/message' => $this->answer([]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            '/api/session/'.self::NESTED.'/form' => $this->answer([]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA, self::NESTED], $outcome->descendants);
    }

    public function test_an_earlier_prompts_work_still_running_is_not_waited_for(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([
                $this->sessionObject([
                    'outcome' => 'succeeded',
                    'time' => ['created' => 1760000000, 'updated' => self::PROMPTED_AT + 1],
                ]),
                $this->resumed(self::ALPHA, ['outcome' => 'failed']),
            ]),
            // For ever, as far as this prompt is concerned, and named by a job
            // whose parent is this prompt's own root.
            '/api/session/active' => $this->answer([self::ALPHA]),
            '/api/experimental/job' => $this->answer([array_replace(
                $this->job(self::ALPHA), ['time' => ['started' => self::PROMPTED_AT - 5]],
            )]),
            // Delegated to by the prompt before this one.
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                $this->userMessage(),
                $this->delegating(self::ALPHA, self::PROMPTED_AT - 5),
            ]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame([self::SESSION], $outcome->sessionIds);
        $this->assertSame([], $outcome->failures);
    }

    public function test_delegations_that_cannot_be_read_are_not_an_absence_of_them(): void
    {
        $outcome = $this->await([
            '/api/session' => $this->answer([$this->sessionObject(), $this->resumed(self::ALPHA)]),
            '/api/session/'.self::SESSION.'/message' => [
                $this->answer([$this->userMessage()]), ['status' => 500, 'body' => 'no'],
            ],
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state);
        $this->assertSame('native_history_unreadable', $outcome->failure);
    }

    public function test_historical_activity_alone_does_not_establish_this_prompt_executed(): void
    {
        config()->set('factory.opencode.completion.timeout', 1);

        $outcome = $this->await([
            // Quiet throughout, and the only assistant message in the session
            // is older than the prompt that was just submitted: a continued
            // session the runtime never woke looks exactly like a finished one
            // from the activity routes alone.
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => 'msg_0001',
                    'type' => 'assistant',
                    'agent' => 'factory-primary',
                    'content' => [['type' => 'text', 'text' => 'Done, last time.']],
                    'time' => ['created' => 1759000001],
                ],
                $this->userMessage(),
            ]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state, $outcome->summary());
        $this->assertSame('execution_never_observed', $outcome->failure);
        $this->assertFalse($outcome->executed);
        $this->assertFalse($outcome->complete());
        $this->assertTrue($outcome->mayStillBeRunning());
    }

    public function test_an_outcome_recorded_after_the_prompt_is_evidence_it_executed(): void
    {
        $outcome = $this->await([
            // No activity was ever observed — the runtime finished between two
            // polls — but the root carries an outcome stamped after the
            // prompt, which is the runtime's own statement that it ran.
            '/api/session' => $this->answer([
                $this->sessionObject(['outcome' => 'success', 'time' => ['created' => 1760000000, 'updated' => 1760000009]]),
            ]),
            '/api/session/'.self::SESSION.'/message' => $this->answer([$this->userMessage()]),
        ], sessionId: self::SESSION);

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->executed);
    }

    /*
    |--------------------------------------------------------------------------
    | The anchor, which is this operation's identity or nothing
    |--------------------------------------------------------------------------
    */

    public function test_an_operation_whose_own_message_is_not_in_the_session_stays_uncertain(): void
    {
        // The session holds a *newer* user message that is somebody else's
        // prompt. An earlier version of this anchored on it, which silently
        // substituted "the latest instruction this session received" for "the
        // instruction this operation submitted" — and in a continued session
        // those are different messages with different descendants.
        $outcome = $this->await([
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => 'msg_somebodyelses000000000001',
                    'type' => 'user',
                    'text' => 'an earlier instruction entirely',
                    'time' => ['created' => self::PROMPTED_AT + 50],
                ],
            ]),
        ]);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state, $outcome->summary());
        $this->assertSame('prompt_not_in_session', $outcome->failure);
        $this->assertNull($outcome->anchor);
        $this->assertStringContainsString('is not this invocation\'s identity', implode(' ', $outcome->notes));
        $this->assertStringContainsString('no boundary was established', implode(' ', $outcome->notes));
    }

    public function test_a_located_message_anchors_the_operation_on_the_runtimes_own_clock(): void
    {
        $outcome = $this->await();

        $this->assertSame(ExecutionOutcome::COMPLETED, $outcome->state, $outcome->summary());
        $this->assertSame(self::PROMPTED_AT, $outcome->anchor);
    }

    /*
    |--------------------------------------------------------------------------
    | Bounds and failures to observe
    |--------------------------------------------------------------------------
    */

    public function test_observation_is_bounded_and_a_timeout_is_not_a_completion(): void
    {
        config()->set('factory.opencode.completion.timeout', 1);

        $outcome = $this->await([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
            '/api/experimental/job' => $this->answer([$this->job(self::ALPHA)]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
        ]);

        $this->assertSame(ExecutionOutcome::TIMEOUT, $outcome->state, $outcome->summary());
        $this->assertFalse($outcome->complete());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertSame([self::SESSION], $outcome->running);
        $this->assertNotSame([], $outcome->jobs);
        $this->assertGreaterThanOrEqual(1000, $outcome->elapsedMs);
        $this->assertStringContainsString('NOT the engineering work', $outcome->summary());
    }

    public function test_a_route_that_will_not_answer_is_uncertain_and_never_a_completion(): void
    {
        $outcome = $this->await([
            '/api/experimental/job' => ['status' => 503, 'body' => '{"_tag":"Unavailable"}'],
        ]);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state, $outcome->summary());
        $this->assertSame('background_jobs_unknown', $outcome->failure);
        $this->assertFalse($outcome->complete());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertStringContainsString('does NOT establish', $outcome->summary());
    }

    public function test_a_dead_transport_mid_observation_is_uncertain(): void
    {
        $outcome = $this->await([
            // The server stops answering between one poll and the next, which
            // is what the native client reports when nothing is listening.
            '/api/session' => [
                $this->answer([$this->sessionObject()]),
                ['refused' => true],
            ],
        ]);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state, $outcome->summary());
        $this->assertFalse($outcome->complete());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertNotSame([], $outcome->observations);
    }

    public function test_a_permission_list_that_will_not_answer_is_uncertain(): void
    {
        $outcome = $this->await([
            '/api/permission/request' => ['status' => 500, 'body' => '{"_tag":"Boom"}'],
        ]);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state);
        $this->assertSame('pending_permissions_unknown', $outcome->failure);
    }

    public function test_it_observes_nothing_for_a_submission_that_was_not_accepted(): void
    {
        $running = $this->started($this->runtime());

        $submission = new PromptSubmission(
            workspaceId: $this->prepared->workspaceId(),
            outcome: PromptSubmission::UNCERTAIN,
            selection: $this->selection(),
            sessionId: self::SESSION,
            reason: 'the request was made and no answer was established',
            sent: true,
        );

        $this->forgetTransportRecords();

        $outcome = app(ExecutionCompletion::class)->await($this->prepared, $running, $submission);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $outcome->state);
        $this->assertSame('prompt_not_accepted', $outcome->failure);
        $this->assertSame([], $this->transportRequests(), 'an unaccepted submission was observed anyway');
    }

    public function test_it_refuses_a_submission_from_another_workspace(): void
    {
        $running = $this->started($this->runtime());

        $submission = new PromptSubmission(
            workspaceId: '01JANOTHERWORKSPACE000000',
            outcome: PromptSubmission::ACCEPTED,
            selection: $this->selection(),
            sessionId: self::SESSION,
            messageId: self::MESSAGE,
            sent: true,
        );

        $this->expectExceptionMessageMatches('/is not this workspace/');

        app(ExecutionCompletion::class)->await($this->prepared, $running, $submission);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Submit one prompt against a ready runtime and then observe it, with the
     * runtime's answers one test is about.
     *
     * The submission runs against an ordinary quiet runtime — that it works is
     * the invocation suite's subject — and the observation's own answers are
     * scripted afterwards, so a test's sequences describe the polling and are
     * not consumed by the submission that preceded it.
     *
     * @param  array<string, mixed>  $observation
     */
    private function await(array $observation = [], ?string $sessionId = null): ExecutionOutcome
    {
        $running = $this->started($this->runtime());

        $submission = app(EngineeringInvocation::class)->submit(
            $this->prepared,
            $running,
            $this->ready(),
            $this->selection(),
            'Do the engineering work.',
            $sessionId,
        );

        $this->assertTrue($submission->accepted(), $submission->summary());
        $this->assertSame(self::MESSAGE, $submission->messageId);

        $this->fakeContainer(['responses' => $this->runtime($observation)]);
        $this->forgetTransportRecords();

        return app(ExecutionCompletion::class)->await($this->prepared, $running, $submission);
    }

    /**
     * A completed, successful readiness verification for this workspace.
     *
     * Constructed rather than performed: what these tests are about is what
     * happens after an accepted prompt, and that readiness verification works
     * is the readiness suite's subject.
     */
    private function ready(): ServerReadiness
    {
        return new ServerReadiness(
            workspaceId: $this->prepared->workspaceId(),
            state: ServerReadiness::READY,
            effective: EffectiveConfiguration::none(),
        );
    }

    private function selection(string $agent = 'factory-primary'): EngineeringSelection
    {
        return app(EngineeringInvocation::class)->authorise($agent);
    }

    /**
     * A resolved runtime that holds one session, answers the prompt route, and
     * is quiet on every activity route.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function runtime(array $overrides = []): array
    {
        return $this->resolvedRuntime(overrides: array_replace([
            '/api/session/active' => $this->answer([]),
            'POST /api/session' => $this->answer($this->sessionObject()),
            '/api/session/'.self::SESSION => $this->answer($this->sessionObject()),
            // Measured: the prompt route answers with the user message,
            // immediately, before the assistant has produced a token.
            'POST /api/session/'.self::SESSION.'/prompt' => $this->answer([
                'id' => self::MESSAGE,
                'sessionID' => self::SESSION,
                'type' => 'user',
                'time' => ['created' => self::PROMPTED_AT],
                'payload' => ['text' => 'the prompt, echoed back as the user message'],
            ]),
            'POST /api/session/'.self::SESSION.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 204, 'body' => ''],
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                $this->userMessage(),
                [
                    'id' => 'msg_0002',
                    'type' => 'assistant',
                    'agent' => 'factory-primary',
                    'model' => ['providerID' => 'sim', 'id' => 'primary'],
                    'content' => [['type' => 'text', 'text' => 'Done.']],
                    'time' => ['created' => self::PROMPTED_AT + 1],
                ],
            ]),
            // The activity routes, all quiet.
            '/api/session' => $this->answer([$this->sessionObject()]),
            '/api/experimental/job' => $this->answer([]),
            '/api/permission/request' => $this->answer([]),
            '/api/session/'.self::SESSION.'/form' => $this->answer([]),
        ], $overrides));
    }

    /**
     * The submitted user message, as the runtime reports it back.
     *
     * @return array<string, mixed>
     */
    private function userMessage(): array
    {
        return [
            'id' => self::MESSAGE,
            'type' => 'user',
            'text' => 'Do the engineering work.',
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => self::PROMPTED_AT],
        ];
    }

    /**
     * One root session object, as the runtime reports it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sessionObject(array $overrides = []): array
    {
        return array_replace([
            'id' => self::SESSION,
            'parentID' => null,
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-primary',
            'model' => ['providerID' => 'sim', 'id' => 'primary'],
            'title' => 'Factory invocation',
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => 1760000000, 'updated' => 1760000001],
        ], $overrides);
    }

    /**
     * One descendant session the runtime created for a native subagent.
     *
     * Created after the prompt by default, which is what makes it this
     * operation's rather than an earlier one's.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function descendant(string $id, ?string $parent = null, array $overrides = []): array
    {
        return array_replace([
            'id' => $id,
            'parentID' => $parent ?? self::SESSION,
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-explorer',
            'model' => ['providerID' => 'sim', 'id' => 'primary'],
            'title' => 'delegated half',
            // Measured: session metadata is opaque to OpenCode and inherited
            // by descendants, including nested ones.
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => self::PROMPTED_AT + 3, 'updated' => self::PROMPTED_AT + 4],
        ], $overrides);
    }

    /**
     * A descendant an earlier prompt created, which the runtime has touched
     * since this one.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function resumed(string $id, array $overrides = []): array
    {
        return $this->descendant($id, overrides: $overrides + [
            'time' => ['created' => 1759000000, 'updated' => self::PROMPTED_AT + 5],
        ]);
    }

    /**
     * A step that delegated, as the runtime persists one: measured, the
     * session it went to is on the finished tool call.
     *
     * @return array<string, mixed>
     */
    private function delegating(string $child, int $at = self::PROMPTED_AT + 5): array
    {
        return [
            'id' => 'msg_delegating'.$at,
            'type' => 'assistant',
            'content' => [[
                'type' => 'tool', 'id' => 'call_1', 'name' => 'subagent',
                'state' => ['status' => 'completed', 'metadata' => ['sessionID' => $child, 'status' => 'running']],
                'time' => ['created' => $at],
            ]],
            'time' => ['created' => $at],
        ];
    }

    /**
     * One background job, in the shape the runtime reports subagent jobs.
     *
     * The job's own id is the child session and its `sessionID` is the parent,
     * which is how a job also names a descendant.
     *
     * @return array<string, mixed>
     */
    private function job(string $child, ?string $parent = null, string $status = 'running'): array
    {
        return [
            'kind' => 'subagent',
            'id' => $child,
            'sessionID' => $parent ?? self::SESSION,
            'childSessionID' => $child,
            'status' => $status,
            'title' => 'delegated half',
            'time' => ['started' => self::PROMPTED_AT + 9],
        ];
    }

    /**
     * One pending permission request.
     *
     * @return array<string, mixed>
     */
    private function permission(): array
    {
        return [
            'id' => 'per_0000000000000000000001',
            'sessionID' => self::SESSION,
            'type' => 'shell',
            'pattern' => 'rm -rf build',
            'title' => 'Run a shell command',
            'time' => ['created' => self::PROMPTED_AT + 2],
        ];
    }

    /**
     * One started server, with the runtime answers one test is about.
     *
     * @param  array<string, mixed>  $responses
     */
    private function started(array $responses): RunningServer
    {
        $this->fakeContainer(['responses' => $responses]);

        $running = app(OpenCodeServer::class)->start($this->prepared);

        $this->invocations = [];
        $this->containerCommands = [];
        $this->forgetTransportRecords();

        return $running;
    }
}
