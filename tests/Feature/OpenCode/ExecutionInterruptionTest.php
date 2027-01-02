<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\EffectiveConfiguration;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\ExecutionInterruption;
use App\OpenCode\InterruptionOutcome;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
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
 * Stopping engineering work that is running, and establishing that it stopped.
 *
 * The workspace, the installed configuration, the server lifecycle, readiness,
 * the transport, the session operations, prompt submission and verified
 * process termination are all real. What is faked is the container and the
 * runtime's own answers, in the shapes the feasibility study measured the real
 * 2.7.0 runtime answering in.
 *
 * **The suite's centre of gravity is that interruption does not cascade.** The
 * study interrupted a root session and watched it stop its own model
 * execution, abandon its in-flight provider call and kill its whole shell
 * process tree — while its descendant stayed `running` with its background job
 * outstanding. Everything here follows from that one measurement.
 *
 * Five properties these tests exist to pin down, in order of how expensive
 * getting them wrong would be:
 *
 * 1. **An accepted interruption is not termination.** `{"interrupted":true}`
 *    is what the runtime said, and confirmation comes only from the activity
 *    routes going quiet across a settling window.
 * 2. **Descendants are interrupted before their parents**, and sessions that
 *    appear *while* interrupting are interrupted too.
 * 3. **Nothing is approved and nothing is answered.** A blocked session is
 *    interrupted like any other, and its pending request is preserved
 *    verbatim and left pending.
 * 4. **No false claim of confirmed termination.** Where nothing could be
 *    established, the outcome is uncertain, the workspace is held, and the
 *    container is left exactly as it is.
 * 5. **Stopping OpenCode is not terminating everything OpenCode started.** A
 *    process the container's init adopts while this is happening is reported
 *    as unaccounted for, whatever else was confirmed.
 *
 * The real pinned executable against real servers in real containers is
 * exercised separately, by hand, and reported in the README.
 */
class ExecutionInterruptionTest extends TestCase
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
        config()->set('factory.opencode.completion.settling', 100);
        config()->set('factory.opencode.completion.poll_interval', 10);
        config()->set('factory.opencode.completion.timeout', 5);

        // Short enough to run in a suite, long enough that confirmation still
        // spans several separate observations — which is the property.
        config()->set('factory.opencode.execution.interruption.settling', 50);
        config()->set('factory.opencode.execution.interruption.poll_interval', 10);
        config()->set('factory.opencode.execution.interruption.deadline', 5);
        config()->set('factory.opencode.execution.interruption.rounds', 3);
        config()->set('factory.opencode.execution.interruption.cleanup_deadline', 10);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Confirmed native interruption
    |--------------------------------------------------------------------------
    */

    public function test_it_interrupts_a_running_primary_session_and_confirms_it_stopped(): void
    {
        $outcome = $this->interrupt([
            '/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true]]),
                $this->answer([]),
            ],
        ]);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->stopped());
        $this->assertTrue($outcome->confirmedNative());
        $this->assertFalse($outcome->confirmedTermination());
        $this->assertFalse($outcome->mayStillBeRunning());
        $this->assertTrue($outcome->contained());
        $this->assertSame([self::SESSION], $outcome->acceptedSessions());
        $this->assertGreaterThanOrEqual(50, $outcome->settledMs);
        $this->assertSame(1, $outcome->rounds);

        // The server was not touched: a confirmed native interruption leaves
        // the runtime running and every session readable.
        $this->assertNull($outcome->shutdown);
        $this->assertNotNull($this->launchedProcess(), 'the server process was terminated unnecessarily');
    }

    public function test_an_accepted_interruption_is_not_treated_as_termination(): void
    {
        // The runtime accepts every interruption and goes on reporting work,
        // which is precisely what the study measured a root doing while its
        // descendant carried on.
        $outcome = $this->interrupt([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertNotSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertNotSame([], $outcome->acceptedSessions());

        foreach ($outcome->interrupts as $interrupt) {
            $this->assertTrue($interrupt->acknowledged);
            $this->assertStringContainsString('not termination', $interrupt->summary());
        }
    }

    public function test_a_tree_that_is_already_quiet_is_not_asked_to_stop_at_all(): void
    {
        $outcome = $this->interrupt();

        $this->assertSame(InterruptionOutcome::QUIET, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->stopped());
        $this->assertFalse($outcome->asked());
        $this->assertSame(0, $outcome->rounds);
        $this->assertSame([], $this->interruptedPaths());
    }

    /*
    |--------------------------------------------------------------------------
    | Descendants
    |--------------------------------------------------------------------------
    */

    public function test_it_interrupts_parallel_subagents_before_their_parent(): void
    {
        $outcome = $this->interrupt([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant(self::ALPHA),
                $this->descendant(self::BETA),
            ]),
            '/api/session/active' => [
                $this->answer([self::ALPHA => [], self::BETA => []]),
                $this->answer([]),
            ],
            '/api/experimental/job' => [
                $this->answer([$this->job(self::ALPHA), $this->job(self::BETA)]),
                $this->answer([]),
            ],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
            'POST /api/session/'.self::ALPHA.'/interrupt' => $this->answer(['interrupted' => true]),
            'POST /api/session/'.self::BETA.'/interrupt' => $this->answer(['interrupted' => true]),
        ]);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertSame([self::SESSION, self::ALPHA, self::BETA], $outcome->sessionIds);

        // Children first, the root last: a parent still executing when its
        // child is told to stop may simply delegate again.
        $this->assertSame([self::ALPHA, self::BETA, self::SESSION], $this->interruptedSessions());
        $this->assertSame([1, 1, 0], array_map(fn ($i) => $i->depth, $outcome->interrupts));
    }

    public function test_it_interrupts_a_nested_subagent_deepest_first(): void
    {
        $outcome = $this->interrupt([
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant(self::BETA),
                // Created by the runtime at the parent's location, with beta —
                // not the root — as its parent.
                $this->descendant(self::NESTED, parent: self::BETA),
            ]),
            '/api/session/active' => [
                $this->answer([self::BETA => [], self::NESTED => []]),
                $this->answer([]),
            ],
            '/api/experimental/job' => [
                $this->answer([$this->job(self::BETA), $this->job(self::NESTED, parent: self::BETA)]),
                $this->answer([]),
            ],
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
            '/api/session/'.self::NESTED.'/form' => $this->answer([]),
            'POST /api/session/'.self::BETA.'/interrupt' => $this->answer(['interrupted' => true]),
            'POST /api/session/'.self::NESTED.'/interrupt' => $this->answer(['interrupted' => true]),
        ]);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertSame([self::NESTED, self::BETA, self::SESSION], $this->interruptedSessions());
        $this->assertSame([2, 1, 0], array_map(fn ($i) => $i->depth, $outcome->interrupts));
    }

    public function test_it_interrupts_a_descendant_discovered_while_interrupting(): void
    {
        $outcome = $this->interrupt([
            // The root is interrupted first, and only then does the runtime
            // report the descendant it had already created.
            '/api/session' => [
                $this->answer([$this->sessionObject()]),
                $this->answer([$this->sessionObject(), $this->descendant(self::ALPHA)]),
            ],
            '/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true]]),
                $this->answer([self::ALPHA => []]),
                $this->answer([]),
            ],
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            'POST /api/session/'.self::ALPHA.'/interrupt' => $this->answer(['interrupted' => true]),
        ]);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA], $outcome->discovered);
        $this->assertContains(self::ALPHA, $outcome->acceptedSessions());
        $this->assertGreaterThanOrEqual(2, $outcome->rounds);
    }

    public function test_a_descendant_that_only_a_job_names_is_still_interrupted(): void
    {
        $outcome = $this->interrupt([
            // The session list has not caught up; the job route names the
            // child directly, which is where a new descendant usually appears.
            '/api/experimental/job' => [
                $this->answer([$this->job(self::BETA)]),
                $this->answer([]),
            ],
            '/api/session/'.self::BETA.'/form' => $this->answer([]),
            'POST /api/session/'.self::BETA.'/interrupt' => $this->answer(['interrupted' => true]),
        ]);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertContains(self::BETA, $outcome->acceptedSessions());
    }

    public function test_an_old_descendant_delegated_to_again_is_interrupted_and_unrelated_history_is_not(): void
    {
        $historical = fn (string $id): array => $this->descendant($id, overrides: [
            'time' => ['created' => 1759000000, 'updated' => self::PROMPTED_AT + 5],
        ]);

        $outcome = $this->interrupt([
            '/api/session' => $this->answer([
                $this->sessionObject(), $historical(self::ALPHA), $historical(self::BETA),
            ]),
            // Beta is still doing what an earlier prompt asked of it, and goes
            // on doing it.
            '/api/session/active' => [$this->answer([self::ALPHA, self::BETA]), $this->answer([self::BETA])],
            '/api/session/'.self::SESSION.'/message' => $this->answer([[
                'id' => 'msg_0002',
                'type' => 'assistant',
                'content' => [[
                    'type' => 'tool', 'id' => 'call_1', 'name' => 'subagent',
                    'state' => ['status' => 'completed', 'metadata' => ['sessionID' => self::ALPHA]],
                    'time' => ['created' => self::PROMPTED_AT + 4],
                ]],
                'time' => ['created' => self::PROMPTED_AT + 4],
            ], $this->userMessage()]),
            '/api/session/'.self::ALPHA.'/message' => $this->answer([]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            'POST /api/session/'.self::ALPHA.'/interrupt' => $this->answer(['interrupted' => true]),
        ], since: self::PROMPTED_AT);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertSame([self::ALPHA, self::SESSION], $this->interruptedSessions());
        $this->assertNotContains(self::BETA, $outcome->sessionIds);
    }

    /*
    |--------------------------------------------------------------------------
    | Blocked sessions
    |--------------------------------------------------------------------------
    */

    public function test_it_interrupts_a_blocked_session_and_answers_nothing(): void
    {
        $outcome = $this->interrupt([
            // Measured: a session awaiting a permission reports itself running
            // indefinitely, so nothing in the runtime will ever end it.
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
            '/api/permission/request' => [
                $this->answer([$this->permission()]),
                $this->answer([$this->permission()]),
                $this->answer([]),
            ],
        ]);

        $this->assertTrue($outcome->asked(), 'a blocked tree was left parked rather than interrupted');
        $this->assertContains(self::SESSION, $outcome->acceptedSessions());

        // Nothing was approved and nothing was answered: the only writes are
        // the interrupt route's own.
        foreach ($this->transportRequests() as $request) {
            if ($request['method'] === 'GET') {
                continue;
            }

            $this->assertStringEndsWith('/interrupt', $request['path'], sprintf(
                'interruption made a %s request to %s; it approves nothing and answers nothing',
                $request['method'],
                $request['path'],
            ));
        }
    }

    public function test_a_permission_that_stays_pending_is_preserved_and_never_answered(): void
    {
        $outcome = $this->interrupt([
            '/api/permission/request' => $this->answer([$this->permission()]),
        ]);

        $this->assertNotSame([], $outcome->blockedOn);
        $this->assertSame('per_0000000000000000000001', $outcome->blockedOn[0]->id);
        $this->assertSame([], $this->requestsTo('POST', '/api/permission/request'));
    }

    /*
    |--------------------------------------------------------------------------
    | Escalation to verified server termination
    |--------------------------------------------------------------------------
    */

    public function test_a_tree_that_will_not_stop_escalates_to_verified_server_termination(): void
    {
        $outcome = $this->interrupt([
            // Accepted every time, and still running every time.
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertSame(InterruptionOutcome::TERMINATED, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->stopped());
        $this->assertFalse($outcome->confirmedNative());
        $this->assertTrue($outcome->confirmedTermination());
        $this->assertSame('interruption_ineffective', $outcome->failure);
        $this->assertSame(3, $outcome->rounds);

        // The existing capability, used unchanged: terminated by PID inside
        // the container and confirmed there.
        $this->assertNotNull($outcome->shutdown);
        $this->assertTrue($outcome->shutdown->signalled);
        $this->assertNull($this->launchedProcess(), 'the server process is still in the container');
    }

    public function test_a_transport_failure_during_interruption_escalates_rather_than_concluding(): void
    {
        $outcome = $this->interrupt([
            // The server stops answering between one poll and the next, which
            // is what the native client reports when nothing is listening.
            '/api/session' => [
                $this->answer([$this->sessionObject()]),
                ['refused' => true],
            ],
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertSame(InterruptionOutcome::TERMINATED, $outcome->state, $outcome->summary());
        $this->assertStringContainsString('could not be observed', (string) $outcome->reason);
        $this->assertNotNull($outcome->shutdown);
    }

    public function test_an_interrupt_route_that_refuses_everything_escalates(): void
    {
        $outcome = $this->interrupt([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
            'POST /api/session/'.self::SESSION.'/interrupt' => ['status' => 503, 'body' => '{"_tag":"Unavailable"}'],
        ]);

        $this->assertSame(InterruptionOutcome::TERMINATED, $outcome->state, $outcome->summary());
        $this->assertSame('interruption_refused', $outcome->failure);
        $this->assertSame([], $outcome->acceptedSessions());
        $this->assertStringContainsString('not one of the', (string) $outcome->reason);
    }

    /*
    |--------------------------------------------------------------------------
    | Uncertainty, and containing it
    |--------------------------------------------------------------------------
    */

    public function test_termination_that_cannot_be_confirmed_is_uncertain_and_holds_the_workspace(): void
    {
        // A process that survives SIGTERM and SIGKILL: the one case where the
        // Factory has run out of things it can establish.
        $this->fakeContainer(['terminate' => 'alive']);

        $outcome = $this->interrupt([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertSame(InterruptionOutcome::UNCERTAIN, $outcome->state, $outcome->summary());
        $this->assertFalse($outcome->stopped());
        $this->assertFalse($outcome->confirmedTermination());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertFalse($outcome->contained());
        $this->assertStringContainsString('NOT established stopped', $outcome->summary());
        $this->assertStringContainsString('could not then be confirmed terminated', $outcome->summary());

        // Contained rather than tidied up: the container and the workspace are
        // exactly as they were, and the next invocation is refused.
        $this->assertTrue($outcome->requiresAdministrativeResolution());
        $this->assertNotNull($outcome->hold);
        $this->assertTrue(app(ExecutionHolds::class)->held($this->prepared));
        $this->assertNotNull($this->launchedProcess());
        $this->assertDirectoryExists($this->workspace->path);
    }

    public function test_a_held_workspace_refuses_to_start_another_server(): void
    {
        $this->fakeContainer(['terminate' => 'alive']);

        $outcome = $this->interrupt([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertTrue($outcome->uncertain());

        $this->expectExceptionMessageMatches('/is held against further engineering execution/');

        app(OpenCodeServer::class)->start($this->prepared);
    }

    public function test_a_held_workspace_refuses_to_submit_another_prompt(): void
    {
        $this->fakeContainer(['terminate' => 'alive']);

        $running = $this->started($this->runtime([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]));

        app(ExecutionInterruption::class)->stop($this->prepared, $running, self::SESSION);

        $this->expectExceptionMessageMatches('/is held against further engineering execution/');

        app(EngineeringInvocation::class)->submit(
            $this->prepared, $running, $this->ready(), $this->selection(), 'Carry on.',
        );
    }

    public function test_an_administrator_can_release_a_hold_and_nothing_else_can(): void
    {
        $holds = app(ExecutionHolds::class);

        $this->fakeContainer(['terminate' => 'alive']);
        $this->interrupt([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertTrue($holds->held($this->prepared));

        $released = $holds->release($this->prepared);

        $this->assertSame($this->prepared->workspaceId(), $released->workspaceId);
        $this->assertFalse($holds->held($this->prepared));
        $this->assertSame(self::SESSION, $released->rootSessionId);
    }

    /*
    |--------------------------------------------------------------------------
    | What OpenCode started and OpenCode did not stop
    |--------------------------------------------------------------------------
    */

    public function test_a_process_init_adopts_while_stopping_is_reported_as_unaccounted_for(): void
    {
        $outcome = $this->interrupt(
            ['/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true]]),
                $this->answer([]),
            ]],
            // A `shell` call made with background: true, re-parented to PID 1
            // when the session that started it was interrupted — which is to
            // say, after the baseline was taken and before the confirmation.
            whileInterrupting: fn (string $path) => str_ends_with($path, '/interrupt')
                ? $this->containerOrphan(2201)
                : null,
        );

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertTrue($outcome->stopped());

        // Confirmed stopping is not confirmed containment, and the outcome
        // keeps them apart.
        $this->assertFalse($outcome->contained());
        $this->assertTrue($outcome->mayStillBeRunning());
        $this->assertSame([2201], $outcome->residual);
        $this->assertFalse($outcome->residualRuntime);
        $this->assertStringContainsString('not the same as terminating every process', $outcome->summary());
        $this->assertTrue($outcome->requiresAdministrativeResolution());
    }

    public function test_a_process_that_was_already_adopted_is_not_reported_as_a_survivor(): void
    {
        // A daemon of the development user's that had nothing to do with this.
        $this->containerOrphan(2100);

        $outcome = $this->interrupt([
            '/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true]]),
                $this->answer([]),
            ],
        ]);

        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertSame([], $outcome->residual);
        $this->assertTrue($outcome->contained());
        $this->assertNull($outcome->hold);
    }

    public function test_the_pinned_runtime_outliving_a_termination_is_named_as_such(): void
    {
        $outcome = $this->interrupt(
            ['/api/session/active' => $this->answer([self::SESSION => ['running' => true]])],
            whileInterrupting: fn (string $path) => str_ends_with($path, '/interrupt')
                ? $this->containerOrphan(2301, runtime: true)
                : null,
        );

        $this->assertSame(InterruptionOutcome::TERMINATED, $outcome->state, $outcome->summary());
        $this->assertSame([2301], $outcome->residual);
        $this->assertTrue($outcome->residualRuntime);
        $this->assertStringContainsString('the pinned executable itself', $outcome->summary());
        $this->assertTrue($outcome->requiresAdministrativeResolution());
    }

    public function test_an_unreadable_process_table_after_a_confirmed_stop_is_a_note_and_not_a_hold(): void
    {
        $outcome = $this->interrupt(
            ['/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true]]),
                $this->answer([]),
            ]],
            whileInterrupting: fn (string $path) => str_ends_with($path, '/interrupt')
                ? $this->fakeContainer(['residue' => 'unavailable'])
                : null,
        );

        // Execution was positively observed to have stopped, which is the
        // stronger evidence; the probe's failure is recorded as what it is.
        $this->assertSame(InterruptionOutcome::INTERRUPTED, $outcome->state, $outcome->summary());
        $this->assertNull($outcome->hold);
        $this->assertNotSame([], $outcome->notes);
        $this->assertStringContainsString('process table could not be read', implode(' ', $outcome->notes));
    }

    public function test_an_unreadable_process_table_after_a_termination_holds_the_workspace(): void
    {
        $outcome = $this->interrupt(
            ['/api/session/active' => $this->answer([self::SESSION => ['running' => true]])],
            whileInterrupting: fn (string $path) => str_ends_with($path, '/interrupt')
                ? $this->fakeContainer(['residue' => 'unavailable'])
                : null,
        );

        $this->assertSame(InterruptionOutcome::TERMINATED, $outcome->state, $outcome->summary());
        $this->assertNotNull($outcome->hold);
        $this->assertStringContainsString('may have left behind', (string) $outcome->hold?->reason);
    }

    /*
    |--------------------------------------------------------------------------
    | What it never does
    |--------------------------------------------------------------------------
    */

    public function test_it_destroys_no_native_session_state(): void
    {
        $this->interrupt([
            '/api/session/active' => [
                $this->answer([self::SESSION => ['running' => true]]),
                $this->answer([]),
            ],
        ]);

        foreach ($this->transportRequests() as $request) {
            $this->assertContains($request['method'], ['GET', 'POST'], sprintf(
                'interruption made a %s request to %s; it deletes nothing',
                $request['method'],
                $request['path'],
            ));
        }

        $this->assertSame([], array_filter(
            $this->transportRequests(),
            fn (array $r) => $r['method'] === 'POST' && ! str_ends_with($r['path'], '/interrupt'),
        ));
    }

    public function test_it_refuses_a_running_server_from_another_workspace(): void
    {
        $running = $this->started($this->runtime());

        $other = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($other);
        $this->fakeDevContainerTooling($other, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $prepared = (new DevContainers)->provision($other);

        $this->expectExceptionMessageMatches('/belongs to workspace/');

        app(ExecutionInterruption::class)->stop($prepared, $running, self::SESSION);
    }

    public function test_it_refuses_a_session_identifier_that_is_not_one(): void
    {
        $running = $this->started($this->runtime());

        $this->expectExceptionMessageMatches('/not a native OpenCode session identifier/');

        app(ExecutionInterruption::class)->stop($this->prepared, $running, '../../etc/passwd');
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Submit one prompt against a ready runtime and then interrupt it, with
     * the runtime's answers one test is about.
     *
     * The submission runs against an ordinary quiet runtime — that it works is
     * the invocation suite's subject — and the interruption's own answers are
     * scripted afterwards, so a test's sequences describe the interruption and
     * are not consumed by the submission that preceded it.
     *
     * @param  array<string, mixed>  $observation
     * @param  (callable(string): void)|null  $whileInterrupting  Something that happens to the container mid-operation.
     * @param  int|null  $since  The operation's anchor, when it had one.
     */
    private function interrupt(
        array $observation = [],
        ?callable $whileInterrupting = null,
        ?int $since = null,
    ): InterruptionOutcome {
        $running = $this->started($this->runtime());

        $submission = app(EngineeringInvocation::class)->submit(
            $this->prepared,
            $running,
            $this->ready(),
            $this->selection(),
            'Do the engineering work.',
        );

        $this->assertTrue($submission->accepted(), $submission->summary());

        $this->fakeContainer([
            'responses' => $this->runtime($observation),
            'onRequest' => $whileInterrupting === null
                ? null
                : fn (string $method, string $path) => $whileInterrupting($path),
        ]);

        $this->forgetTransportRecords();

        return app(ExecutionInterruption::class)->stop(
            $this->prepared,
            $running,
            (string) $submission->sessionId,
            $since,
        );
    }

    /** Every interrupt request made, as paths, in order. @return array<int, string> */
    private function interruptedPaths(): array
    {
        return array_values(array_map(
            fn (array $request) => $request['path'],
            array_filter(
                $this->transportRequests(),
                fn (array $r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/interrupt'),
            ),
        ));
    }

    /** The sessions that were interrupted, in order, deduplicated by round. @return array<int, string> */
    private function interruptedSessions(): array
    {
        $sessions = array_map(
            fn (string $path) => (string) preg_replace('#^/api/session/(.+)/interrupt$#', '$1', $path),
            $this->interruptedPaths(),
        );

        // Only the first round is the subject of an ordering assertion: later
        // rounds interrupt the same tree again, in the same order.
        return array_values(array_slice($sessions, 0, count(array_unique($sessions))));
    }

    /** Every request the transport made to one route. @return array<int, array<string, mixed>> */
    private function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->transportRequests(),
            fn (array $request) => $request['method'] === $method && $request['path'] === $path,
        ));
    }

    /** A completed, successful readiness verification for this workspace. */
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
     * A resolved runtime that holds one session, answers the prompt route,
     * accepts interruptions, and is quiet on every activity route.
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
            'POST /api/session/'.self::SESSION.'/prompt' => $this->answer([
                'id' => self::MESSAGE,
                'sessionID' => self::SESSION,
                'type' => 'user',
                'time' => ['created' => self::PROMPTED_AT],
                'payload' => ['text' => 'the prompt, echoed back as the user message'],
            ]),
            'POST /api/session/'.self::SESSION.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 204, 'body' => ''],
            // Measured against the real pinned runtime: {"interrupted":true}.
            'POST /api/session/'.self::SESSION.'/interrupt' => $this->answer(['interrupted' => true]),
            '/api/session/'.self::SESSION.'/message' => $this->answer([$this->userMessage()]),
            '/api/session' => $this->answer([$this->sessionObject()]),
            '/api/experimental/job' => $this->answer([]),
            '/api/permission/request' => $this->answer([]),
            '/api/session/'.self::SESSION.'/form' => $this->answer([]),
        ], $overrides));
    }

    /** @return array<string, mixed> */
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
            'metadata' => [NativeSessions::WORKSPACE_KEY => $this->prepared->workspaceId()],
            'time' => ['created' => self::PROMPTED_AT + 3, 'updated' => self::PROMPTED_AT + 4],
        ], $overrides);
    }

    /**
     * One background job, in the shape the runtime reports subagent jobs.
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
            'time' => ['started' => self::PROMPTED_AT + 3],
        ];
    }

    /**
     * One pending permission request, in the shape the real runtime answers.
     *
     * @return array<string, mixed>
     */
    private function permission(): array
    {
        return [
            'id' => 'per_0000000000000000000001',
            'sessionID' => self::SESSION,
            'action' => 'shell',
            'resources' => ['rm -rf build'],
            'source' => ['type' => 'tool', 'messageID' => 'msg_0002'],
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
