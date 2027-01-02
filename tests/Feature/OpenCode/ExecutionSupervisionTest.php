<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\EffectiveConfiguration;
use App\OpenCode\EngineeringInvocation;
use App\OpenCode\EngineeringSelection;
use App\OpenCode\ExecutionHolds;
use App\OpenCode\ExecutionOutcome;
use App\OpenCode\ExecutionSupervision;
use App\OpenCode\InterruptionOutcome;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\RunningServer;
use App\OpenCode\ServerReadiness;
use App\OpenCode\SupervisedExecution;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The deadline on engineering work itself, and what happens when it expires.
 *
 * The distinction this suite exists to defend is between two ceilings that
 * look identical from a distance:
 *
 * - **The observation ceiling** bounds *looking*. Reaching it produces
 *   `ExecutionOutcome::TIMEOUT`, which stops the watching and stops nothing
 *   else — the engineering work may still be running inside the container.
 * - **The execution deadline** bounds *the work*. Reaching it produces the
 *   same timeout outcome, unchanged, and then begins a bounded interruption of
 *   the whole session tree, which is what actually ends it.
 *
 * Both outcomes are then reported, side by side, and neither is allowed to
 * rewrite the other. **Interrupted work is never a successful completion**,
 * and nothing is resumed, retried or redispatched.
 */
class ExecutionSupervisionTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    private const SESSION = 'ses_factory0000000000000001';

    private const ALPHA = 'ses_factoryalpha000000000001';

    private const MESSAGE = 'msg_user0000000000000000001';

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
        config()->set('factory.opencode.completion.settling', 50);
        config()->set('factory.opencode.completion.poll_interval', 10);
        // Deliberately generous: what ends a run in these tests is the
        // execution deadline, which is the thing under test.
        config()->set('factory.opencode.completion.timeout', 30);
        config()->set('factory.opencode.execution.deadline', 1);
        config()->set('factory.opencode.execution.interruption.settling', 50);
        config()->set('factory.opencode.execution.interruption.poll_interval', 10);
        config()->set('factory.opencode.execution.interruption.deadline', 5);
        config()->set('factory.opencode.execution.interruption.rounds', 3);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Work that finishes on its own
    |--------------------------------------------------------------------------
    */

    public function test_an_execution_that_finishes_on_its_own_is_not_interrupted(): void
    {
        $supervised = $this->execute();

        $this->assertSame(ExecutionOutcome::COMPLETED, $supervised->execution->state, $supervised->summary());
        $this->assertFalse($supervised->interrupted());
        $this->assertTrue($supervised->successful());
        $this->assertFalse($supervised->mayStillBeRunning());
        $this->assertNull($supervised->interruption);
        $this->assertSame([], $this->interruptRequests());
    }

    public function test_an_execution_that_fails_is_not_interrupted_either(): void
    {
        // A failure was observed reaching rest, which is the opposite of an
        // uncertainty: there is nothing left running to stop.
        $supervised = $this->execute([
            '/api/session' => $this->answer([$this->sessionObject([
                'outcome' => 'failed',
                'time' => ['created' => 1760000000, 'updated' => self::PROMPTED_AT + 5],
            ])]),
        ]);

        $this->assertSame(ExecutionOutcome::FAILED, $supervised->execution->state, $supervised->summary());
        $this->assertFalse($supervised->interrupted());
        $this->assertFalse($supervised->successful());
        $this->assertSame([], $this->interruptRequests());
    }

    /*
    |--------------------------------------------------------------------------
    | The execution deadline
    |--------------------------------------------------------------------------
    */

    public function test_the_execution_deadline_expiring_interrupts_the_tree(): void
    {
        // Running right up until it is told to stop, and quiet the instant it
        // is: the native behaviour the study measured for a session's own
        // model execution.
        $supervised = $this->execute([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        // The observation outcome is untouched by what happened afterwards.
        $this->assertSame(ExecutionOutcome::TIMEOUT, $supervised->execution->state, $supervised->summary());
        $this->assertTrue($supervised->deadlineExpired());
        $this->assertSame([self::SESSION], $supervised->execution->running);
        $this->assertStringContainsString('NOT the engineering work', $supervised->execution->summary());

        // And the interruption outcome is a separate claim about a separate
        // thing, made by a separate component.
        $this->assertTrue($supervised->interrupted());
        $this->assertSame(InterruptionOutcome::INTERRUPTED, $supervised->interruption?->state);
        $this->assertStringContainsString('execution deadline passed', (string) $supervised->interruptedBecause);
        $this->assertNotSame([], $this->interruptRequests());
    }

    public function test_interruption_is_scoped_to_this_executions_own_boundary(): void
    {
        // A descendant this session had long before this prompt arrived, and
        // which nothing reports running. It belongs to whatever ran here last
        // time, and interrupting it on this execution's behalf would be the
        // Factory stopping work it never started.
        $historical = 'ses_factoryhistoric000000001';

        $supervised = $this->execute([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
            '/api/session' => $this->answer([
                $this->sessionObject(),
                $this->descendant($historical, overrides: [
                    'time' => ['created' => self::PROMPTED_AT - 500, 'updated' => self::PROMPTED_AT - 400],
                ]),
            ]),
            '/api/session/'.$historical.'/form' => $this->answer([]),
        ]);

        $this->assertTrue($supervised->interrupted(), $supervised->summary());
        $this->assertSame([self::SESSION], $this->interruptedSessions());
        $this->assertNotContains($historical, $supervised->interruption?->sessionIds ?? []);
        $this->assertSame(self::PROMPTED_AT, $supervised->execution->anchor);
    }

    public function test_interrupted_work_is_never_reported_as_a_successful_completion(): void
    {
        $supervised = $this->execute([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertFalse($supervised->successful());
        $this->assertFalse($supervised->execution->successful());
        $this->assertTrue($supervised->interruption?->stopped());

        // Stopping it cleanly is a good outcome for the container and not a
        // good outcome for the task, and the two do not get confused.
        $this->assertFalse($supervised->mayStillBeRunning());
        $this->assertFalse($supervised->execution->objectiveAchieved());
    }

    public function test_the_deadline_is_the_factorys_own_and_may_be_given_per_execution(): void
    {
        config()->set('factory.opencode.execution.deadline', 3600);

        $supervised = $this->execute(
            ['/api/session/active' => $this->answer([self::SESSION => ['running' => true]])],
            deadlineMs: 400,
        );

        $this->assertSame(ExecutionOutcome::TIMEOUT, $supervised->execution->state, $supervised->summary());
        $this->assertSame(400, $supervised->deadlineMs);
        $this->assertGreaterThanOrEqual(400, $supervised->execution->elapsedMs);
        $this->assertTrue($supervised->interrupted());
    }

    public function test_nothing_interrupted_is_ever_resumed_or_resubmitted(): void
    {
        $this->execute([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
        ]);

        $this->assertCount(
            1,
            array_filter(
                $this->transportRequests(),
                fn (array $r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/prompt'),
            ),
            'the instruction was submitted more than once',
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Waiting for a human
    |--------------------------------------------------------------------------
    */

    public function test_a_blocked_tree_is_interrupted_and_nothing_is_approved(): void
    {
        $supervised = $this->execute([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
            '/api/permission/request' => [
                $this->answer([$this->permission()]),
                $this->answer([$this->permission()]),
                $this->answer([]),
            ],
        ]);

        $this->assertSame(ExecutionOutcome::BLOCKED, $supervised->execution->state, $supervised->summary());
        $this->assertTrue($supervised->interrupted());
        $this->assertStringContainsString('waiting for a human', (string) $supervised->interruptedBecause);

        // The pending request is preserved verbatim and left pending.
        $this->assertNotSame([], $supervised->execution->blockedOn);
        $this->assertSame('per_0000000000000000000001', $supervised->execution->blockedOn[0]->id);

        foreach ($this->transportRequests() as $request) {
            if ($request['method'] === 'GET' || str_ends_with($request['path'], '/interrupt')) {
                continue;
            }

            $this->assertContains($request['path'], [
                '/api/session',
                '/api/session/'.self::SESSION.'/agent',
                '/api/session/'.self::SESSION.'/model',
                '/api/session/'.self::SESSION.'/prompt',
            ], sprintf('supervision made a %s request to %s', $request['method'], $request['path']));
        }
    }

    public function test_a_blocked_tree_may_be_left_for_a_human_instead(): void
    {
        config()->set('factory.opencode.execution.interrupt_when_blocked', false);

        $supervised = $this->execute([
            '/api/session/active' => $this->answer([self::SESSION => ['running' => true]]),
            '/api/permission/request' => $this->answer([$this->permission()]),
        ]);

        $this->assertSame(ExecutionOutcome::BLOCKED, $supervised->execution->state, $supervised->summary());
        $this->assertFalse($supervised->interrupted());
        $this->assertTrue($supervised->mayStillBeRunning());
        $this->assertSame([], $this->interruptRequests());
    }

    /*
    |--------------------------------------------------------------------------
    | Uncertainty
    |--------------------------------------------------------------------------
    */

    public function test_an_execution_that_could_not_be_observed_is_interrupted_rather_than_assumed_finished(): void
    {
        $supervised = $this->execute([
            '/api/experimental/job' => [
                $this->answer([]),
                ['status' => 503, 'body' => '{"_tag":"Unavailable"}'],
                $this->answer([]),
            ],
        ]);

        $this->assertSame(ExecutionOutcome::UNCERTAIN, $supervised->execution->state, $supervised->summary());
        $this->assertTrue($supervised->interrupted());
        $this->assertStringContainsString('does not establish that anything stopped', (string) $supervised->interruptedBecause);
    }

    public function test_an_uncontainable_container_holds_the_workspace_and_removes_nothing(): void
    {
        $this->fakeContainer(['terminate' => 'alive']);

        // Nothing stops: the interruptions are accepted, the tree goes on
        // reporting work, and the server survives SIGTERM and SIGKILL.
        $supervised = $this->execute(
            ['/api/session/active' => $this->answer([self::SESSION => ['running' => true]])],
            stopsOnInterruption: false,
        );

        $this->assertSame(InterruptionOutcome::UNCERTAIN, $supervised->interruption?->state);
        $this->assertTrue($supervised->mayStillBeRunning());
        $this->assertTrue($supervised->requiresAdministrativeResolution());
        $this->assertNotNull($supervised->hold());
        $this->assertTrue(app(ExecutionHolds::class)->held($this->prepared));

        // Nothing was removed: the container, the checkout and the native
        // session state are the evidence of what was running.
        $this->assertNotNull($this->launchedProcess());
        $this->assertDirectoryExists($this->workspace->repositoryPath);
    }

    public function test_a_descendant_still_running_at_the_deadline_is_interrupted_too(): void
    {
        $supervised = $this->execute([
            '/api/session' => $this->answer([$this->sessionObject(), $this->descendant(self::ALPHA)]),
            '/api/session/active' => $this->answer([self::ALPHA => []]),
            '/api/session/'.self::ALPHA.'/form' => $this->answer([]),
            'POST /api/session/'.self::ALPHA.'/interrupt' => $this->answer(['interrupted' => true]),
        ]);

        $this->assertSame(ExecutionOutcome::TIMEOUT, $supervised->execution->state, $supervised->summary());
        $this->assertSame([self::ALPHA], $supervised->execution->descendants);
        $this->assertContains(self::ALPHA, (array) $supervised->interruption?->acceptedSessions());

        // Children before parents, every time.
        $this->assertSame(
            [self::ALPHA, self::SESSION],
            array_slice($this->interruptedSessions(), 0, 2),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Submit one prompt against a ready runtime and supervise it.
     *
     * @param  array<string, mixed>  $observation
     * @param  bool  $stopsOnInterruption  Whether the faked runtime actually stops when it is told to.
     */
    private function execute(
        array $observation = [],
        ?int $deadlineMs = null,
        bool $stopsOnInterruption = true,
    ): SupervisedExecution {
        // An interrupted session stops executing: the study measured a
        // session's own model execution, its in-flight provider call and its
        // whole shell process tree all gone the moment it was interrupted.
        // The fixture reproduces that rather than scripting a fixed number of
        // "still running" answers, so what ends these runs is the deadline and
        // not a list running out.
        $stopsWhenInterrupted = function (string $method, string $path) use ($stopsOnInterruption): void {
            if ($stopsOnInterruption && str_ends_with($path, '/interrupt')) {
                $this->fakeContainer['responses']['/api/session/active'] = $this->answer([]);
            }
        };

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
            'onRequest' => $stopsWhenInterrupted,
        ]);

        return app(ExecutionSupervision::class)->execute($this->prepared, $running, $submission, $deadlineMs);
    }

    /** Every interrupt request made. @return array<int, array<string, mixed>> */
    private function interruptRequests(): array
    {
        return array_values(array_filter(
            $this->transportRequests(),
            fn (array $r) => $r['method'] === 'POST' && str_ends_with($r['path'], '/interrupt'),
        ));
    }

    /** The sessions that were interrupted, in order. @return array<int, string> */
    private function interruptedSessions(): array
    {
        return array_values(array_map(
            fn (array $r) => (string) preg_replace('#^/api/session/(.+)/interrupt$#', '$1', $r['path']),
            $this->interruptRequests(),
        ));
    }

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
            'POST /api/session/'.self::SESSION.'/interrupt' => $this->answer(['interrupted' => true]),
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

    /** @return array<string, mixed> */
    private function permission(): array
    {
        return [
            'id' => 'per_0000000000000000000001',
            'sessionID' => self::SESSION,
            'action' => 'shell',
            'resources' => ['rm -rf build'],
            'time' => ['created' => self::PROMPTED_AT + 2],
        ];
    }

    /** @param  array<string, mixed>  $responses */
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
