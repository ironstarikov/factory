<?php

namespace Tests\Feature\OpenCode;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The administrative server lifecycle command.
 *
 * It is the only way an operator reaches the server lifecycle in this
 * milestone, and it is deliberately minimal, so what is asserted is as much
 * about what it refuses as about what it reports: no port, password or
 * container may be supplied through an argument, reporting must change
 * nothing, no secret may ever be displayed, and a server that will not start
 * must leave the Factory Request's lifecycle exactly as it was.
 */
class ServerCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const CANARY = 'synthetic-canary-deepseek-7f3a';

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->approveConfiguration();
        $this->provideEngineeringCredentials(['FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => self::CANARY]);
        $this->fakeDownload($archive);
        $this->fakeContainer();
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Starting
    |--------------------------------------------------------------------------
    */

    public function test_it_starts_a_server_and_reports_what_it_started(): void
    {
        $request = $this->configuredRequest();

        $this->artisan('factory:opencode:server', ['request' => $request->id, '--start' => true])
            ->expectsOutputToContain('Started a private OpenCode server')
            ->expectsOutputToContain('http://127.0.0.1:')
            ->expectsOutputToContain('container-local')
            ->expectsOutputToContain('2.7.0')
            ->expectsOutputToContain('This is a started server, not an engineering-ready one')
            ->assertSuccessful();
    }

    public function test_it_accepts_no_port_password_container_or_provider(): void
    {
        $definition = app(Kernel::class)->all()['factory:opencode:server']->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));

        foreach (array_keys($definition->getOptions()) as $option) {
            $this->assertContains($option, [
                'start', 'stop',
                // Laravel's own global options.
                'help', 'quiet', 'verbose', 'version', 'ansi', 'no-ansi', 'no-interaction',
                'env',
            ], sprintf('The command accepts an unexpected option [%s].', $option));
        }
    }

    public function test_it_refuses_both_verbs_at_once_without_touching_anything(): void
    {
        $request = $this->configuredRequest();

        $this->artisan('factory:opencode:server', [
            'request' => $request->id,
            '--start' => true,
            '--stop' => true,
        ])
            ->expectsOutputToContain('Choose one of --start and --stop')
            ->assertFailed();

        $this->assertSame([], $this->containerCommands);
    }

    public function test_an_unknown_request_is_refused(): void
    {
        $this->artisan('factory:opencode:server', ['request' => 'nope', '--start' => true])
            ->expectsOutputToContain('No Factory Request [nope] exists')
            ->assertFailed();
    }

    public function test_a_request_with_no_prepared_environment_is_refused(): void
    {
        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
        ]);

        $this->artisan('factory:opencode:server', ['request' => $request->id, '--start' => true])
            ->expectsOutputToContain('no prepared development environment')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    */

    public function test_without_a_verb_it_reports_and_changes_nothing(): void
    {
        $request = $this->configuredRequest();

        $this->artisan('factory:opencode:server', ['request' => $request->id])
            ->expectsOutputToContain('lifecycle is "absent"')
            ->expectsOutputToContain('A server may be started in this workspace')
            ->assertSuccessful();

        $this->assertSame([], $this->containerProcesses());
    }

    public function test_it_reports_a_running_server_without_signalling_it(): void
    {
        $request = $this->configuredRequest();

        app(OpenCodeServer::class)->start($request->preparedWorkspace());
        $processes = $this->containerProcesses();

        $this->artisan('factory:opencode:server', ['request' => $request->id])
            ->expectsOutputToContain('lifecycle is "running"')
            ->expectsOutputToContain('will be refused in this workspace')
            ->expectsOutputToContain('there is no automatic recovery here by design')
            ->assertSuccessful();

        $this->assertSame($processes, $this->containerProcesses());
    }

    /*
    |--------------------------------------------------------------------------
    | Stopping
    |--------------------------------------------------------------------------
    */

    public function test_it_stops_a_server_and_reports_the_termination(): void
    {
        $request = $this->configuredRequest();

        app(OpenCodeServer::class)->start($request->preparedWorkspace());

        $this->artisan('factory:opencode:server', ['request' => $request->id, '--stop' => true])
            ->expectsOutputToContain('is confirmed stopped')
            ->expectsOutputToContain('graceful, on SIGTERM')
            ->expectsOutputToContain('Native session state, the data directory')
            ->assertSuccessful();

        $this->assertSame([], $this->containerProcesses());
    }

    public function test_stopping_a_workspace_with_no_server_fails_without_changing_the_request(): void
    {
        $request = $this->configuredRequest();

        $this->artisan('factory:opencode:server', ['request' => $request->id, '--stop' => true])
            ->expectsOutputToContain('has no Factory-owned OpenCode server to stop')
            ->expectsOutputToContain('(unchanged)')
            ->assertFailed();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->fresh()->status);
    }

    public function test_a_failed_start_does_not_change_the_request_lifecycle(): void
    {
        $request = $this->configuredRequest();
        $this->fakeContainer(['launch' => 'died']);

        $this->artisan('factory:opencode:server', ['request' => $request->id, '--start' => true])
            ->expectsOutputToContain('Could not manage the OpenCode server')
            ->expectsOutputToContain('Nothing was retried, reclaimed or repaired')
            ->expectsOutputToContain('(unchanged)')
            ->assertFailed();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->fresh()->status);
    }

    /*
    |--------------------------------------------------------------------------
    | Secrets
    |--------------------------------------------------------------------------
    */

    public function test_it_never_displays_a_credential_or_a_password(): void
    {
        $request = $this->configuredRequest();

        $this->artisan('factory:opencode:server', ['request' => $request->id, '--start' => true])
            ->doesntExpectOutputToContain(self::CANARY)
            ->doesntExpectOutputToContain('OPENCODE_SERVER_PASSWORD')
            ->assertSuccessful();

        $this->artisan('factory:opencode:server', ['request' => $request->id])
            ->doesntExpectOutputToContain(self::CANARY)
            ->doesntExpectOutputToContain('OPENCODE_SERVER_PASSWORD')
            ->assertSuccessful();
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** A Factory Request with a runtime and a configuration already installed. */
    private function configuredRequest(): FactoryRequest
    {
        $request = $this->preparedRequest();
        $prepared = $request->preparedWorkspace();

        app(OpenCodeInstallation::class)->install($prepared);
        app(OpenCodeConfiguration::class)->configure($prepared);

        $this->invocations = [];
        $this->containerTransfers = [];
        $this->containerCommands = [];

        return $request;
    }

    /**
     * A Factory Request with a real workspace and a prepared environment
     * recorded on it, exactly as the execution pipeline leaves one.
     */
    private function preparedRequest(): FactoryRequest
    {
        $workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($workspace);

        $this->fakeDevContainerTooling($workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $prepared = (new DevContainers)->provision($workspace);

        $request = FactoryRequest::factory()->create([
            'status' => FactoryRequestStatus::Qualified,
            'strategy' => QualificationStrategy::FixBug->value,
            'qualification_result' => ['accepted' => true, 'strategy' => QualificationStrategy::FixBug->value],
        ]);

        $request->claimForExecution($workspace->id);
        $request->recordWorkspaceLocation($workspace->id, $workspace->path);
        $request->recordAcquiredSource($workspace->id, $workspace->commit);
        $request->recordPreparedWorkspace($workspace->id, FactoryRequest::environmentOf($prepared));

        $this->assertInstanceOf(PreparedWorkspace::class, $request->preparedWorkspace());

        return $request;
    }
}
