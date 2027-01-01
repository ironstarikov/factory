<?php

namespace Tests\Feature\OpenCode;

use App\Enums\FactoryRequestStatus;
use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\OpenCode\OpenCodeInstallation;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * The two administrative configuration commands.
 *
 * They are the only way an operator reaches runtime configuration in this
 * milestone, so what is asserted is as much about what they refuse as about
 * what they report: no provider, model, path or credential may be supplied
 * through an argument, inspection must change nothing, no credential value
 * may ever be displayed, and a configuration that would not install must
 * leave the Factory Request's lifecycle exactly as it was.
 */
class ConfigurationCommandTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private const CANARY = 'synthetic-canary-deepseek-7f3a';

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);
        $this->fakeContainer();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY']);

        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | factory:opencode:configure
    |--------------------------------------------------------------------------
    */

    public function test_configure_installs_the_approved_configuration_and_reports_it(): void
    {
        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('Installed the approved OpenCode configuration')
            ->expectsOutputToContain('/etc/opencode/opencode.json')
            ->expectsOutputToContain('deepseek/deepseek-flash#non-thinking')
            ->expectsOutputToContain('factory-primary (primary)')
            ->expectsOutputToContain('factory-explorer (subagent)')
            ->expectsOutputToContain('no OpenCode server was started and no model was invoked')
            ->assertSuccessful();
    }

    public function test_configure_is_idempotent(): void
    {
        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])->assertSuccessful();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('already has the approved OpenCode configuration')
            ->expectsOutputToContain('nothing was transferred')
            ->assertSuccessful();
    }

    public function test_configure_reports_credential_presence_and_never_a_value(): void
    {
        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = self::CANARY;

        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('FACTORY_ENGINEERING_DEEPSEEK_API_KEY — present')
            ->doesntExpectOutputToContain(self::CANARY)
            ->assertSuccessful();
    }

    public function test_configure_installs_without_credentials_and_says_so(): void
    {
        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('FACTORY_ENGINEERING_DEEPSEEK_API_KEY — absent')
            ->expectsOutputToContain('fails before any model executes')
            ->assertSuccessful();
    }

    public function test_configure_reports_a_missing_runtime_rather_than_installing_one(): void
    {
        $request = $this->preparedRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('has no OpenCode runtime installed')
            ->expectsOutputToContain('factory:opencode:install')
            ->assertFailed();

        $this->assertSame([], $this->transfers());
    }

    public function test_configure_leaves_the_request_lifecycle_alone_when_it_fails(): void
    {
        $request = $this->configurableRequest();
        $this->approveConfiguration($this->configurationWith('model', 'mystery/model'));

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('does not resolve')
            ->expectsOutputToContain('(unchanged)')
            ->assertFailed();

        $this->assertSame(FactoryRequestStatus::Prepared, $request->fresh()->status);
    }

    public function test_configure_accepts_only_a_request_identifier(): void
    {
        $definition = $this->app->make(Kernel::class)
            ->all()['factory:opencode:configure']
            ->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));
        $this->assertSame([], array_keys($definition->getOptions()));
    }

    /*
    |--------------------------------------------------------------------------
    | factory:opencode:config:inspect
    |--------------------------------------------------------------------------
    */

    public function test_inspect_reports_an_unconfigured_workspace_as_a_normal_answer(): void
    {
        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:config:inspect', ['request' => $request->id])
            ->expectsOutputToContain('has no OpenCode configuration installed')
            ->expectsOutputToContain('factory:opencode:configure')
            ->assertSuccessful();
    }

    public function test_inspect_reports_the_installed_configuration_without_changing_anything(): void
    {
        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = self::CANARY;

        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])->assertSuccessful();

        $this->containerTransfers = [];
        $this->containerCommands = [];

        $this->artisan('factory:opencode:config:inspect', ['request' => $request->id])
            ->expectsOutputToContain('is the approved baseline')
            ->expectsOutputToContain('/opt/factory/state/opencode/data')
            ->expectsOutputToContain('FACTORY_ENGINEERING_DEEPSEEK_API_KEY — present')
            ->expectsOutputToContain('Verifying the effective runtime configuration requires starting a server')
            ->doesntExpectOutputToContain(self::CANARY)
            ->assertSuccessful();

        $this->assertSame([], $this->transfers());
        $this->assertSame([], $this->commandsAs('root'));
    }

    public function test_inspect_reports_a_deliberately_changed_baseline(): void
    {
        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])->assertSuccessful();

        $this->approveConfiguration($this->configurationWith('agent.factory-primary.prompt', 'Something different.'));

        $this->artisan('factory:opencode:config:inspect', ['request' => $request->id])
            ->expectsOutputToContain('is not the approved baseline')
            ->expectsOutputToContain('Installing it into this workspace is a deliberate act')
            ->assertSuccessful();
    }

    public function test_inspect_never_dumps_the_configuration_document(): void
    {
        $request = $this->configurableRequest();

        $this->artisan('factory:opencode:configure', ['request' => $request->id])->assertSuccessful();

        $this->artisan('factory:opencode:config:inspect', ['request' => $request->id])
            ->doesntExpectOutputToContain('You are the Factory')
            ->doesntExpectOutputToContain('baseURL')
            ->assertSuccessful();
    }

    public function test_inspect_accepts_only_a_request_identifier(): void
    {
        $definition = $this->app->make(Kernel::class)
            ->all()['factory:opencode:config:inspect']
            ->getDefinition();

        $this->assertSame(['request'], array_keys($definition->getArguments()));
        $this->assertSame([], array_keys($definition->getOptions()));
    }

    public function test_an_unknown_request_is_reported(): void
    {
        $this->artisan('factory:opencode:config:inspect', ['request' => 'nothing'])
            ->expectsOutputToContain('No Factory Request [nothing] exists.')
            ->assertFailed();
    }

    public function test_a_request_with_no_prepared_environment_is_reported(): void
    {
        $request = FactoryRequest::factory()->create(['status' => FactoryRequestStatus::Qualified]);

        $this->artisan('factory:opencode:configure', ['request' => $request->id])
            ->expectsOutputToContain('has no prepared development environment')
            ->assertFailed();
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** A prepared request whose workspace already has the approved runtime. */
    private function configurableRequest(): FactoryRequest
    {
        $request = $this->preparedRequest();

        app(OpenCodeInstallation::class)->install($request->preparedWorkspace());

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
