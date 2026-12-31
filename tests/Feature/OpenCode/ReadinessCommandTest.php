<?php

namespace Tests\Feature\OpenCode;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\DevContainers;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The administrative readiness command.
 *
 * It is the only way an operator reaches readiness verification in this
 * milestone, and what it refuses matters as much as what it reports: nothing
 * about what counts as ready may be supplied through an argument, a failed
 * readiness must prevent engineering work and still stop the server it
 * started, no readiness check may create a session or call a model, and no
 * credential may ever reach the terminal — the native configuration routes
 * resolve one into every answer it reads.
 */
class ReadinessCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const CANARY = 'sim-canary-DEEPSEEK-0001';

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
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    public function test_it_reports_a_ready_runtime_and_stops_the_server_it_started(): void
    {
        $request = $this->configuredRequest($this->resolvedRuntime());

        $this->artisan('factory:opencode:ready', ['request' => $request->id])
            ->expectsOutputToContain('Started a private OpenCode server')
            ->expectsOutputToContain('ready')
            ->expectsOutputToContain('https://api.deepseek.com/v1')
            ->expectsOutputToContain('This runtime is ready for engineering work')
            ->expectsOutputToContain('Readiness is resolution, not authentication')
            ->expectsOutputToContain('confirmed stopped')
            ->assertSuccessful();

        $this->assertSame([], $this->containerProcesses(), 'The server was left running.');
    }

    public function test_a_configuration_mismatch_prevents_engineering_work_and_still_stops_the_server(): void
    {
        $request = $this->configuredRequest($this->resolvedRuntime(overrides: [
            '/api/agent/factory-reviewer' => $this->answer(['code' => 'AgentNotFoundError'], 404),
        ]));

        $this->artisan('factory:opencode:ready', ['request' => $request->id])
            ->expectsOutputToContain('NOT ready for engineering work')
            ->expectsOutputToContain('agent [factory-reviewer] is configured and did not resolve')
            ->expectsOutputToContain('permanent, configuration-shaped failure')
            ->expectsOutputToContain('confirmed stopped')
            ->assertFailed();

        $this->assertSame([], $this->containerProcesses(), 'The server was left running after a failed readiness.');
        $this->assertSame(
            FactoryRequestStatus::Prepared,
            $request->fresh()->status,
            'A runtime that is not ready says nothing about whether the Factory accepted the work.',
        );
    }

    public function test_a_readiness_timeout_is_reported_as_one_and_not_as_a_mismatch(): void
    {
        config()->set('factory.opencode.readiness.timeout', 1);

        $request = $this->configuredRequest($this->resolvedRuntime(overrides: [
            '/api/provider' => $this->answer([]),
        ]));

        $this->artisan('factory:opencode:ready', ['request' => $request->id])
            ->expectsOutputToContain('NOT ready for engineering work')
            ->expectsOutputToContain('provider [deepseek] has not resolved')
            ->expectsOutputToContain('never finished initialising')
            ->assertFailed();
    }

    public function test_it_never_prints_the_credential_the_configuration_routes_resolve(): void
    {
        $request = $this->configuredRequest($this->resolvedRuntime());

        // The fixture resolves this credential into every provider and model
        // answer readiness reads, exactly as the real runtime does.
        $this->artisan('factory:opencode:ready', ['request' => $request->id])
            ->doesntExpectOutputToContain(self::CANARY)
            ->doesntExpectOutputToContain('apiKey')
            ->assertSuccessful();
    }

    public function test_it_keeps_the_server_running_only_when_asked_to(): void
    {
        $request = $this->configuredRequest($this->resolvedRuntime());

        $this->artisan('factory:opencode:ready', ['request' => $request->id, '--keep' => true])
            ->expectsOutputToContain('ready for engineering work')
            ->assertSuccessful();

        $this->assertCount(1, $this->containerProcesses());
    }

    public function test_it_accepts_nothing_that_would_let_a_caller_decide_what_ready_means(): void
    {
        $definition = app(Kernel::class)->all()['factory:opencode:ready']->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));

        foreach (array_keys($definition->getOptions()) as $option) {
            $this->assertContains($option, [
                'agent', 'keep',
                // Laravel's own global options.
                'help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction',
                'env',
            ], sprintf('The command accepts an unexpected option [%s].', $option));
        }
    }

    public function test_an_unknown_primary_agent_is_refused(): void
    {
        $request = $this->configuredRequest($this->resolvedRuntime());

        $this->artisan('factory:opencode:ready', ['request' => $request->id, '--agent' => 'nope'])
            ->expectsOutputToContain('No primary agent [nope] is declared')
            ->assertFailed();
    }

    public function test_an_unknown_request_is_refused_without_touching_anything(): void
    {
        $this->artisan('factory:opencode:ready', ['request' => 'nope'])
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

        $this->artisan('factory:opencode:ready', ['request' => $request->id])
            ->expectsOutputToContain('has no prepared development environment')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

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

        return $request->fresh();
    }
}
