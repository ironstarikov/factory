<?php

namespace Tests\Feature\OpenCode;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\OpenCode\NativeSessions;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\DevContainers;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The administrative session and prompt command.
 *
 * It is the only way an operator reaches engineering invocation in this
 * milestone, and the things it refuses are the point of it:
 *
 * - **It will not spend money.** A provider the administrator has not declared
 *   simulated is refused before a server is even started. Durable invocation
 *   recording does not exist yet, so a paid invocation begun by hand would
 *   spend money the Factory could not afterwards account for.
 * - **It will not submit to a runtime that is not ready**, and it still stops
 *   the server it started when it refuses.
 * - **It will not report acceptance as completion**, and says so out loud.
 * - **The prompt never reaches a host argument list.** It is read from a file
 *   and delivered over standard input into the container.
 */
class PromptCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const SESSION = 'ses_factory0000000000000001';

    private const CANARY = 'sim-canary-DEEPSEEK-0001';

    /** Prompt files this test wrote, removed again in tearDown. @var array<int, string> */
    private array $promptFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->approveConfiguration();
        $this->provideEngineeringCredentials(['FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => self::CANARY]);
        $this->fakeDownload($archive);
        $this->fakeContainer();

        config()->set('factory.opencode.readiness.timeout', 2);
    }

    protected function tearDown(): void
    {
        foreach ($this->promptFiles as $file) {
            @unlink($file);
        }

        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | The simulated-provider boundary
    |--------------------------------------------------------------------------
    */

    public function test_it_refuses_a_provider_the_administrator_has_not_declared_simulated(): void
    {
        // The shipped configuration runs on a real provider. Authorising it
        // admits it to the command that keeps a record, and not to this one.
        config()->set('factory.opencode.invocation.authorised_providers', ['deepseek']);
        config()->set('factory.opencode.invocation.simulated_providers', ['sim']);

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])
            ->expectsOutputToContain('is not one of this installation\'s simulated providers')
            ->expectsOutputToContain('Nothing was submitted')
            ->assertFailed();

        $this->assertSame([], $this->containerProcesses(), 'A server was started for a refused selection.');
        $this->assertSame([], $this->transportRequests());
    }

    public function test_an_unauthorised_model_is_refused_before_anything_is_started(): void
    {
        $request = $this->configuredRequest($this->runtime());

        // A real model of a declared provider that no administrator wrote
        // down: the runtime would resolve it from the provider's catalogue.
        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--model' => 'deepseek/deepseek-v4-pro',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])
            ->expectsOutputToContain('is not one this Factory authorises')
            ->assertFailed();

        $this->assertSame([], $this->containerProcesses());
    }

    public function test_an_unknown_primary_agent_is_refused_before_anything_is_started(): void
    {
        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', ['request' => $request->id, '--agent' => 'nope'])
            ->expectsOutputToContain('No primary agent [nope] is declared')
            ->assertFailed();

        $this->assertSame([], $this->containerProcesses());
    }

    /*
    |--------------------------------------------------------------------------
    | Sessions
    |--------------------------------------------------------------------------
    */

    public function test_it_creates_a_session_and_submits_nothing_without_a_prompt_file(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', ['request' => $request->id, '--agent' => 'factory-primary'])
            ->expectsOutputToContain(self::SESSION)
            ->expectsOutputToContain('No prompt file was given, so nothing was submitted')
            ->expectsOutputToContain('confirmed stopped')
            ->assertSuccessful();

        $this->assertSame([], $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
        $this->assertSame([], $this->containerProcesses(), 'The server was left running.');
    }

    public function test_it_records_the_factory_request_on_a_session_it_creates(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', ['request' => $request->id, '--agent' => 'factory-primary'])
            ->assertSuccessful();

        $metadata = $this->bodyOf('POST', '/api/session')['metadata'];

        $this->assertSame($request->id, $metadata[NativeSessions::REQUEST_KEY]);
        $this->assertArrayHasKey(NativeSessions::WORKSPACE_KEY, $metadata);
    }

    /*
    |--------------------------------------------------------------------------
    | Submission
    |--------------------------------------------------------------------------
    */

    public function test_it_submits_a_prompt_and_refuses_to_call_acceptance_completion(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--model' => 'deepseek/deepseek-reasoner#high',
            '--file' => $this->promptFile('Write EXPERIMENT.txt in the repository root.'),
        ])
            ->expectsOutputToContain('deepseek/deepseek-reasoner#high')
            ->expectsOutputToContain('Accepted')
            ->expectsOutputToContain('Acceptance is not completion')
            ->expectsOutputToContain('confirmed stopped')
            ->assertSuccessful();

        // The selection lives on the session: the pinned runtime's prompt
        // body carries neither an agent nor a model.
        $this->assertSame(
            ['providerID' => 'deepseek', 'id' => 'deepseek-reasoner', 'variant' => 'high'],
            $this->bodyOf('POST', '/api/session')['model'],
        );
    }

    public function test_it_observes_execution_through_to_completion_when_asked(): void
    {
        $this->permitTheConfiguredProvider();
        $this->observeQuickly();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write EXPERIMENT.txt in the repository root.'),
            '--await' => true,
        ])
            ->expectsOutputToContain('Accepted')
            ->expectsOutputToContain('Observing execution')
            ->expectsOutputToContain('Completed')
            ->expectsOutputToContain('Execution completion is not achievement')
            ->expectsOutputToContain('confirmed stopped')
            ->assertSuccessful();
    }

    public function test_it_reports_a_runtime_that_is_waiting_for_a_human_and_approves_nothing(): void
    {
        $this->permitTheConfiguredProvider();
        $this->observeQuickly();

        $request = $this->configuredRequest($this->runtime([
            // Measured: a session awaiting a permission reports itself running
            // indefinitely, which is why "blocked" is an outcome of its own.
            '/api/session/active' => [
                $this->answer([]),
                $this->answer([self::SESSION => ['running' => true]]),
            ],
            '/api/permission/request' => $this->answer([[
                'id' => 'per_0000000000000000000001',
                'sessionID' => self::SESSION,
                'type' => 'shell',
                'pattern' => 'rm -rf build',
                'title' => 'Run a shell command',
                'time' => ['created' => 1760000004],
            ]]),
        ]));

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Delete the build directory.'),
            '--await' => true,
        ])
            ->expectsOutputToContain('Accepted')
            ->expectsOutputToContain('Blocked')
            ->expectsOutputToContain('waiting for a human')
            // A blocked tree is interrupted rather than left parked for ever:
            // nothing here answers a permission, so nothing would ever end it.
            ->expectsOutputToContain('Interrupting, because')
            ->expectsOutputToContain('Left unanswered')
            ->assertFailed();

        // Nothing was approved and nothing was answered: the only writes in
        // the whole run are the submission's own and the interrupt route's,
        // and no reply route was touched at all.
        foreach ($this->transportRequests() as $request) {
            if ($request['method'] === 'GET') {
                continue;
            }

            $this->assertContains($request['path'], [
                '/api/session',
                '/api/session/'.self::SESSION.'/interrupt',
                '/api/session/'.self::SESSION.'/prompt',
                '/api/session/'.self::SESSION.'/agent',
                '/api/session/'.self::SESSION.'/model',
            ], sprintf('the command made an unexpected %s to %s', $request['method'], $request['path']));

            $this->assertStringNotContainsString('/reply', (string) $request['path']);
        }
    }

    public function test_without_await_it_says_acceptance_is_not_completion_and_waits_for_nothing(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write EXPERIMENT.txt.'),
        ])
            ->expectsOutputToContain('Acceptance is not completion')
            ->expectsOutputToContain('pass --await')
            ->assertSuccessful();

        foreach ($this->transportRequests() as $req) {
            $this->assertNotSame('/api/experimental/job', $req['path'], 'something observed execution unasked');
        }
    }

    public function test_the_prompt_text_never_reaches_a_host_argument_list(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('CANARY-PROMPT-TEXT-0002'),
        ])->assertSuccessful();

        foreach ($this->invocations as $invocation) {
            $this->assertStringNotContainsString('CANARY-PROMPT-TEXT-0002', $invocation['command']);
        }
    }

    public function test_it_continues_an_existing_session(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--session' => self::SESSION,
            '--file' => $this->promptFile('Continue: summarise what you already did.'),
        ])
            ->expectsOutputToContain('Accepted')
            ->assertSuccessful();

        $this->assertSame([], $this->requestsTo('POST', '/api/session'), 'It created a session instead of continuing one.');
    }

    public function test_it_lists_the_sessions_messages_when_asked(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write the file.'),
            '--messages' => true,
        ])
            ->expectsOutputToContain('Write the experiment file.')
            ->assertSuccessful();
    }

    public function test_it_refuses_to_submit_to_a_runtime_that_is_not_ready_and_still_stops_the_server(): void
    {
        $this->permitTheConfiguredProvider();

        config()->set('factory.opencode.readiness.timeout', 1);

        $request = $this->configuredRequest($this->runtime(['/api/provider' => $this->answer([])]));

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write the file.'),
        ])
            ->expectsOutputToContain('NOT ready for engineering work, so nothing was submitted')
            ->expectsOutputToContain('confirmed stopped')
            ->assertFailed();

        $this->assertSame([], $this->requestsTo('POST', '/api/session'));
        $this->assertSame([], $this->containerProcesses());
    }

    public function test_an_uncertain_submission_is_reported_as_uncertain_and_never_resubmitted(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime([
            'POST /api/session/'.self::SESSION.'/prompt' => ['refused' => true],
        ]));

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write the file.'),
        ])
            ->expectsOutputToContain('Uncertain')
            ->expectsOutputToContain('deliberately NOT resubmitted')
            ->assertFailed();

        $this->assertCount(1, $this->requestsTo('POST', '/api/session/'.self::SESSION.'/prompt'));
    }

    public function test_it_never_changes_the_requests_lifecycle_status(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write the file.'),
        ])->assertSuccessful();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->fresh()->status);
    }

    public function test_it_never_prints_the_credential_the_configuration_routes_resolve(): void
    {
        $this->permitTheConfiguredProvider();

        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => $this->promptFile('Write the file.'),
            '--messages' => true,
        ])
            ->doesntExpectOutputToContain(self::CANARY)
            ->doesntExpectOutputToContain('apiKey')
            ->assertSuccessful();
    }

    public function test_it_accepts_nothing_that_would_let_a_caller_reconfigure_the_runtime(): void
    {
        $definition = app(Kernel::class)->all()['factory:opencode:prompt']->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));

        foreach (array_keys($definition->getOptions()) as $option) {
            $this->assertContains($option, [
                'agent', 'model', 'variant', 'session', 'file', 'await', 'deadline', 'messages', 'keep',
                // Laravel's own global options.
                'help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction',
                'env',
            ], sprintf('The command accepts an unexpected option [%s].', $option));
        }
    }

    public function test_an_unreadable_prompt_file_is_refused(): void
    {
        $request = $this->configuredRequest($this->runtime());

        $this->artisan('factory:opencode:prompt', [
            'request' => $request->id,
            '--agent' => 'factory-primary',
            '--file' => '/no/such/prompt.txt',
        ])
            ->expectsOutputToContain('No readable prompt file')
            ->assertFailed();

        $this->assertSame([], $this->containerProcesses());
    }

    public function test_an_unknown_request_is_refused_without_touching_anything(): void
    {
        $this->artisan('factory:opencode:prompt', ['request' => 'nope', '--agent' => 'factory-primary'])
            ->expectsOutputToContain('No Factory Request [nope] exists')
            ->assertFailed();

        $this->assertSame([], $this->containerCommands);
    }

    public function test_a_request_without_a_prepared_environment_is_refused(): void
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
        ]);

        $this->artisan('factory:opencode:prompt', ['request' => $request->id, '--agent' => 'factory-primary'])
            ->expectsOutputToContain('has no prepared development environment')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /**
     * Declare the shipped configuration's provider simulated, for the tests
     * that need a submission to get past the command's own boundary.
     *
     * The suite makes no model call of any kind — the whole container is
     * faked — so this only moves where the refusal is asserted. Which
     * providers are simulated is an administrator's declaration, and this is a
     * test acting as one.
     */
    private function permitTheConfiguredProvider(): void
    {
        config()->set('factory.opencode.invocation.simulated_providers', ['sim', 'deepseek']);
    }

    /** One prompt, in a file, because a prompt on a command line is a prompt in the process table. */
    private function promptFile(string $text): string
    {
        $path = sys_get_temp_dir().'/factory-prompt-'.bin2hex(random_bytes(6)).'.txt';

        file_put_contents($path, $text);

        $this->promptFiles[] = $path;

        return $path;
    }

    /**
     * The native answers of a resolved runtime that also holds one session.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function runtime(array $overrides = []): array
    {
        $session = [
            'id' => self::SESSION,
            'parentID' => null,
            'location' => ['directory' => '/workspaces/repository'],
            'agent' => 'factory-primary',
            'model' => ['providerID' => 'deepseek', 'id' => 'deepseek-chat', 'variant' => 'default'],
            'title' => 'Factory invocation',
            'metadata' => [],
            'time' => ['created' => 1760000000, 'updated' => 1760000001],
        ];

        return $this->resolvedRuntime(overrides: array_replace([
            '/api/session/active' => $this->answer([]),
            'POST /api/session' => $this->answer($session),
            '/api/session/'.self::SESSION => $this->answer($session),
            'POST /api/session/'.self::SESSION.'/prompt' => $this->answer([
                'id' => 'msg_user0000000000000000001',
                'sessionID' => self::SESSION,
                'type' => 'user',
                'time' => ['created' => 1760000002],
                'payload' => ['text' => 'the user message, echoed back'],
                'delivery' => 'steer',
            ]),
            'POST /api/session/'.self::SESSION.'/agent' => ['status' => 204, 'body' => ''],
            'POST /api/session/'.self::SESSION.'/model' => ['status' => 204, 'body' => ''],
            '/api/session/'.self::SESSION.'/message' => $this->answer([
                [
                    'id' => 'msg_user0000000000000000001',
                    'type' => 'user',
                    'text' => 'Write the experiment file.',
                    'time' => ['created' => 1760000002],
                ],
                [
                    'id' => 'msg_0002',
                    'type' => 'assistant',
                    'agent' => 'factory-primary',
                    'content' => [['type' => 'text', 'text' => 'Done.']],
                    'time' => ['created' => 1760000003],
                ],
            ]),
            // The activity routes completion detection composes, all quiet.
            // Read only with --await; harmless to every other run.
            '/api/session' => $this->answer([$session]),
            '/api/experimental/job' => $this->answer([]),
            '/api/permission/request' => $this->answer([]),
            '/api/session/'.self::SESSION.'/form' => $this->answer([]),
        ], $overrides));
    }

    /**
     * Observe with a settling window short enough for a test suite.
     *
     * The window's duration is configuration; that completion requires one at
     * all, and several separate observations within it, is the property — and
     * that is pinned down in ExecutionCompletionTest rather than here.
     */
    private function observeQuickly(): void
    {
        config()->set('factory.opencode.completion.settling', 50);
        config()->set('factory.opencode.completion.poll_interval', 10);
        config()->set('factory.opencode.completion.timeout', 2);
        config()->set('factory.opencode.execution.deadline', 2);
        config()->set('factory.opencode.execution.interruption.settling', 50);
        config()->set('factory.opencode.execution.interruption.poll_interval', 10);
        config()->set('factory.opencode.execution.interruption.deadline', 2);
        config()->set('factory.opencode.execution.interruption.rounds', 2);
    }

    /**
     * A Factory Request with a runtime, a configuration, and a runtime that
     * answers one scripted set of native responses.
     *
     * @param  array<string, mixed>  $responses
     */
    private function configuredRequest(array $responses): FactoryRequest
    {
        $workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($workspace);

        $this->fakeDevContainerTooling($workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $prepared = (new DevContainers)->provision($workspace);

        app(OpenCodeInstallation::class)->install($prepared);
        app(OpenCodeConfiguration::class)->configure($prepared);

        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value],
        ]);

        $request->claimForExecution($workspace->id);
        $request->recordWorkspaceLocation($workspace->id, $workspace->path);
        $request->recordAcquiredSource($workspace->id, $workspace->commit);
        $request->recordPreparedWorkspace($workspace->id, FactoryRequest::environmentOf($prepared));

        $this->fakeContainer(['responses' => $responses]);

        $this->invocations = [];
        $this->containerTransfers = [];
        $this->containerCommands = [];
        $this->forgetTransportRecords();

        return $request->fresh();
    }

    /**
     * Every transport request made to one route.
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestsTo(string $method, string $path): array
    {
        return array_values(array_filter(
            $this->transportRequests(),
            fn (array $request) => $request['method'] === $method && $request['path'] === $path,
        ));
    }

    /**
     * The decoded JSON body of the one request made to one route.
     *
     * @return array<string, mixed>
     */
    private function bodyOf(string $method, string $path): array
    {
        $requests = $this->requestsTo($method, $path);

        $this->assertCount(1, $requests, sprintf('expected exactly one "%s %s"', $method, $path));

        return (array) json_decode((string) $requests[0]['body'], true);
    }
}
