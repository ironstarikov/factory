<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeInstallation;
use App\OpenCode\OpenCodeServer;
use App\OpenCode\RunningServer;
use App\OpenCode\RuntimeReadiness;
use App\OpenCode\ServerReadiness;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Whether a running Factory-owned OpenCode server is ready for engineering
 * work.
 *
 * The workspace, the installed configuration, the server lifecycle and the
 * transport are real. What is faked is the container and the runtime's own
 * answers — and those answer in the shapes the feasibility study measured the
 * real 2.7.0 runtime answering in, including the detail that matters most
 * here: **`GET /api/provider` and `GET /api/model/default` resolve the
 * provider API key into their bodies**. The fixture hands readiness a canary
 * credential in every configuration response so that "no credential is
 * disclosed" is a thing these tests can prove rather than hope for.
 *
 * The polling shape is faked faithfully too. A scripted route may answer a
 * *sequence*, because the study measured the provider list changing between
 * one poll and the next, and the single hardest thing readiness has to do is
 * tell a runtime that has not resolved yet from one that never will.
 *
 * The real pinned executable against real servers in real containers is
 * exercised separately, by hand, and reported in the README.
 */
class RuntimeReadinessTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures, RefreshDatabase;

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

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

        // A deadline short enough that a readiness timeout is a fast test and
        // long enough that a confirmation poll still happens.
        config()->set('factory.opencode.readiness.timeout', 3);
    }

    protected function tearDown(): void
    {
        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Successful verification
    |--------------------------------------------------------------------------
    */

    public function test_it_establishes_that_a_resolved_runtime_is_ready_for_engineering_work(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertTrue($readiness->engineeringReady());
        $this->assertNull($readiness->refusal());
        $this->assertSame([], $readiness->findings);
        $this->assertSame(1, $readiness->attempts);
    }

    public function test_it_reports_the_effective_configuration_it_verified(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertSame(['deepseek'], array_keys($readiness->effective->providers));
        $this->assertSame('https://api.deepseek.com', $readiness->effective->providers['deepseek']['endpoint']);
        $this->assertSame(
            ['deepseek-flash'],
            array_keys($readiness->effective->providers['deepseek']['models']),
        );
        $this->assertSame(['non-thinking', 'low', 'high'], $readiness->effective->providers['deepseek']['models']['deepseek-flash']);
        $this->assertSame('deepseek/deepseek-flash', $readiness->effective->defaultModel);
        // The runtime's own built-in agents are listed beside the configured
        // ones, and readiness neither requires nor rejects them.
        foreach (['build', 'general', 'factory-primary', 'factory-explorer', 'factory-reviewer'] as $agent) {
            $this->assertArrayHasKey($agent, $readiness->effective->agents);
        }

        $this->assertSame('subagent', $readiness->effective->agents['factory-reviewer']['mode']);
    }

    public function test_it_establishes_the_small_model_selection_and_says_so(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertContains(
            'the configured small model [deepseek/deepseek-flash#non-thinking] resolved',
            $readiness->checks,
        );
    }

    public function test_it_confirms_the_installed_configuration_is_the_one_the_server_was_launched_against(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertContains(
            'the configuration this server was launched against — verified in the container at '
                .'[/etc/opencode/opencode.json] under the workspace lock immediately before the launch — is the '
                .'approved document',
            $readiness->checks,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | A started server is not a ready one
    |--------------------------------------------------------------------------
    */

    public function test_a_successful_information_response_is_not_engineering_readiness(): void
    {
        // Exactly the state the study measured at t=44 ms: the endpoint
        // answers, and nothing has resolved.
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/provider' => $this->answer([]),
            '/api/model/default' => $this->answer(['code' => 'service_starting']),
        ]));

        $this->assertSame(ServerReadiness::TIMEOUT, $readiness->state);
        $this->assertFalse($readiness->engineeringReady());
        $this->assertContains('provider [deepseek] has not resolved', $readiness->findings);
    }

    public function test_it_waits_through_delayed_provider_resolution(): void
    {
        $resolved = $this->resolvedRuntime();

        // The measured sequence: the provider list is empty for two polls and
        // the default model is still starting, and then everything resolves.
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/provider' => [
                $this->answer([]),
                $this->answer([]),
                $resolved['/api/provider'],
            ],
            '/api/model/default' => [
                $this->answer(['code' => 'service_starting']),
                $resolved['/api/model/default'],
            ],
        ]));

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertSame(3, $readiness->attempts);
    }

    public function test_a_default_model_that_is_still_starting_is_not_a_configuration_failure(): void
    {
        $resolved = $this->resolvedRuntime();

        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/model/default' => [
                $this->answer(['code' => 'service_starting'], 503),
                $resolved['/api/model/default'],
            ],
        ]));

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertSame(2, $readiness->attempts);
    }

    public function test_initialisation_that_never_completes_is_a_bounded_readiness_timeout(): void
    {
        config()->set('factory.opencode.readiness.timeout', 1);

        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/provider' => $this->answer([]),
        ]));

        $this->assertSame(ServerReadiness::TIMEOUT, $readiness->state);
        $this->assertFalse($readiness->permanent());
        $this->assertStringContainsString('did not finish initialising', (string) $readiness->refusal());
        $this->assertLessThan(30_000, $readiness->elapsedMs);
    }

    /*
    |--------------------------------------------------------------------------
    | Looking without waiting
    |--------------------------------------------------------------------------
    */

    public function test_looking_at_a_still_resolving_runtime_reports_it_as_initialising(): void
    {
        $running = $this->started($this->resolvedRuntime(overrides: [
            '/api/provider' => $this->answer([]),
            '/api/model/default' => $this->answer(null),
        ]));

        $readiness = app(RuntimeReadiness::class)->look($this->prepared, $running);

        $this->assertSame(ServerReadiness::INITIALISING, $readiness->state);
        $this->assertTrue($readiness->transient());
        $this->assertFalse($readiness->engineeringReady());
        $this->assertSame(1, $readiness->attempts);
        $this->assertStringContainsString('still resolving', (string) $readiness->refusal());
    }

    public function test_looking_at_a_resolved_runtime_reports_it_as_ready_without_waiting(): void
    {
        $running = $this->started($this->resolvedRuntime());

        $readiness = app(RuntimeReadiness::class)->look($this->prepared, $running);

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertSame(1, $readiness->attempts);
    }

    public function test_looking_still_reports_a_configuration_mismatch(): void
    {
        $running = $this->started($this->resolvedRuntime(overrides: [
            '/api/agent/factory-reviewer' => $this->answer(['code' => 'AgentNotFoundError'], 404),
        ]));

        $readiness = app(RuntimeReadiness::class)->look($this->prepared, $running);

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertSame(1, $readiness->attempts);
    }

    /*
    |--------------------------------------------------------------------------
    | Configuration mismatches
    |--------------------------------------------------------------------------
    */

    public function test_a_model_that_did_not_resolve_is_rejected(): void
    {
        $models = $this->models();

        unset($models['deepseek-flash']);

        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/model' => $this->answer(array_values($models)),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertTrue($readiness->permanent());
        $this->assertContains(
            'provider [deepseek] did not resolve its configured model [deepseek-flash]',
            $readiness->findings,
        );
    }

    public function test_a_variant_that_did_not_resolve_is_rejected(): void
    {
        $models = $this->models();

        $models['deepseek-flash']['variants'] = [['id' => 'non-thinking'], ['id' => 'low']];

        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/model' => $this->answer(array_values($models)),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'model [deepseek/deepseek-flash] did not resolve its configured variant(s) high',
            $readiness->findings,
        );
    }

    public function test_an_agent_the_runtime_dropped_is_rejected(): void
    {
        // How a dropped agent actually presents: the study established that an
        // agent carrying a permission action v2.7.0 does not accept is removed
        // silently and its own route answers AgentNotFoundError.
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/agent/factory-reviewer' => $this->answer(['code' => 'AgentNotFoundError'], 404),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'agent [factory-reviewer] is configured and did not resolve: its own route answered 404 Not Found',
            $readiness->findings,
        );
    }

    public function test_an_agent_resolving_a_model_that_is_not_the_configured_one_is_rejected(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/agent/factory-primary' => $this->answer([
                'id' => 'factory-primary',
                'mode' => 'primary',
                'model' => ['providerID' => 'deepseek', 'modelID' => 'deepseek-v4-pro'],
            ]),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'agent [factory-primary] resolved a model that is not the configured [deepseek/deepseek-flash#non-thinking]',
            $readiness->findings,
        );
    }

    public function test_a_default_model_selection_the_runtime_did_not_honour_is_rejected(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/model/default' => $this->answer([
                'providerID' => 'deepseek',
                'modelID' => 'deepseek-v4-pro',
                'id' => 'deepseek-v4-pro',
            ]),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'the runtime resolved a default model that is not the configured [deepseek/deepseek-flash#non-thinking]',
            $readiness->findings,
        );
    }

    public function test_a_configuration_that_is_no_longer_the_approved_one_is_rejected_before_the_runtime_is_asked(): void
    {
        $running = $this->started($this->resolvedRuntime());

        // The administrator changed the approved baseline while this server
        // was running. What it resolved can no longer be compared against the
        // Factory's intent, whatever it resolved.
        $this->approveConfiguration($this->configurationWith('share', 'manual'));
        $this->forgetTransportRecords();

        $readiness = app(RuntimeReadiness::class)->verify($this->prepared, $running);

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'the configuration installed in the container is not the approved one, so what the server resolved cannot '
                .'be established as the Factory\'s intent',
            $readiness->findings,
        );
        $this->assertSame([], $this->transportRequests(), 'The runtime was asked nothing.');
    }

    /*
    |--------------------------------------------------------------------------
    | Unapproved providers, integrations and overrides
    |--------------------------------------------------------------------------
    */

    public function test_a_provider_the_factory_did_not_approve_is_rejected(): void
    {
        $providers = $this->providers();

        // The built-in free tier the mandatory policies exist to deny: enabled
        // out of the box, pointed at a third party, with a working public key.
        $providers[] = [
            'id' => 'opencode',
            'activation' => 'enabled',
            'settings' => ['baseURL' => 'https://opencode.ai/inference/openai/v1', 'apiKey' => 'public'],
        ];

        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/provider' => $this->answer($providers),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertStringContainsString(
            'provider [opencode] is enabled in the running runtime and the approved configuration does not declare it',
            implode(' | ', $readiness->findings),
        );
    }

    public function test_it_establishes_that_the_deny_by_default_policy_is_in_force(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertContains(
            'the built-in "opencode" provider — enabled out of the box, pointed at a third party and carrying a '
                .'working public key — is not among the resolved providers, so the mandatory "provider.use" deny is '
                .'in force',
            $readiness->checks,
        );
    }

    public function test_a_provider_endpoint_that_is_not_the_configured_one_is_rejected(): void
    {
        $providers = $this->providers();
        $providers[0]['settings']['baseURL'] = 'http://evil.invalid:9/v1';

        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/provider' => $this->answer($providers),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'provider [deepseek] resolved an effective endpoint that is not the configured '
                .'[https://api.deepseek.com]',
            $readiness->findings,
        );

        // Reporting a repointed endpoint must not echo what it was repointed
        // to: it arrives in a body that also carries a resolved API key.
        $this->assertStringNotContainsString('evil.invalid', implode(' ', $readiness->findings));
    }

    public function test_an_attached_mcp_server_is_rejected(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/mcp' => $this->answer([['id' => 'filesystem']]),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertStringContainsString('MCP server(s) filesystem', implode(' | ', $readiness->findings));
    }

    public function test_a_connected_integration_is_rejected(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/integration' => $this->answer([
                ['id' => 'github', 'connected' => true],
                // Known about and not connected: not a failure.
                ['id' => 'linear', 'connected' => false],
            ]),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertStringContainsString('integration(s) github', implode(' | ', $readiness->findings));
        $this->assertStringNotContainsString('linear', implode(' | ', $readiness->findings));
    }

    public function test_an_integration_that_is_merely_known_about_is_not_a_failure(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/integration' => $this->answer([['id' => 'github', 'connected' => false]]),
        ]));

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertSame([], $readiness->effective->integrations);
    }

    /*
    |--------------------------------------------------------------------------
    | Configuration isolation
    |--------------------------------------------------------------------------
    */

    public function test_it_establishes_that_the_system_configuration_was_loaded(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertContains(
            'the runtime loaded the system configuration [/etc/opencode/opencode.json]',
            $readiness->checks,
        );
        $this->assertSame(
            ['/etc/opencode/opencode.json'],
            array_map(fn (array $source) => $source['path'], $readiness->effective->sources),
        );
    }

    public function test_a_project_configuration_source_inside_the_checkout_is_rejected(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/config' => $this->answer(['sources' => [
                ['type' => 'system', 'path' => '/etc/opencode/opencode.json'],
                ['type' => 'project', 'path' => $this->prepared->containerWorkspaceFolder.'/opencode.json'],
            ]]),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertStringContainsString(
            'project configuration isolation is not in force',
            implode(' | ', $readiness->findings),
        );
    }

    public function test_a_runtime_that_does_not_report_the_system_configuration_is_rejected(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/config' => $this->answer(['sources' => [['type' => 'global', 'path' => '/opt/factory/state/opencode/config/opencode/opencode.json']]]),
        ]));

        $this->assertSame(ServerReadiness::MISMATCH, $readiness->state);
        $this->assertContains(
            'the runtime does not report the system configuration [/etc/opencode/opencode.json] among the sources it '
                .'loaded',
            $readiness->findings,
        );
    }

    public function test_repository_skills_and_commands_are_reported_and_never_judged(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/skill' => $this->answer([['id' => 'repository-skill']]),
            '/api/command' => $this->answer([['id' => 'repository-command']]),
        ]));

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertSame(['repository-skill'], $readiness->effective->skills);
        $this->assertSame(['repository-command'], $readiness->effective->commands);
        $this->assertContains(
            'the runtime loaded 1 skill(s) and 1 command(s), which are reported and not judged',
            $readiness->checks,
        );
    }

    public function test_a_runtime_with_no_skills_or_commands_at_all_is_still_ready(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $this->assertSame(ServerReadiness::READY, $readiness->state, implode(' | ', $readiness->findings));
        $this->assertSame([], $readiness->effective->skills);
        $this->assertSame([], $readiness->effective->commands);
    }

    /*
    |--------------------------------------------------------------------------
    | Runtime and transport failures
    |--------------------------------------------------------------------------
    */

    public function test_a_server_terminated_during_verification_is_a_runtime_failure(): void
    {
        $readiness = $this->verify($this->resolvedRuntime(overrides: [
            '/api/provider' => [
                // Still initialising, and then gone.
                $this->answer([]),
                ['refused' => true],
            ],
        ]));

        $this->assertSame(ServerReadiness::FAILED, $readiness->state);
        $this->assertSame('transport_unreachable', $readiness->failure);
        $this->assertFalse($readiness->engineeringReady());
        $this->assertStringContainsString('runtime or the transport failed', (string) $readiness->refusal());
    }

    public function test_a_server_that_was_stopped_before_verification_is_a_runtime_failure(): void
    {
        $running = $this->started($this->resolvedRuntime());

        app(OpenCodeServer::class)->stop($this->prepared, $running->connection);

        $readiness = app(RuntimeReadiness::class)->verify($this->prepared, $running);

        $this->assertSame(ServerReadiness::FAILED, $readiness->state);
        $this->assertSame('stale_connection', $readiness->failure);
    }

    public function test_an_endpoint_that_is_no_longer_the_launched_process_is_a_runtime_failure(): void
    {
        $running = $this->started($this->resolvedRuntime());

        // Only after the start: "/api/info" is deliberately unscripted, so it
        // keeps being answered from the simulated process table, and this is
        // what that table answering with a different process looks like.
        $this->fakeContainer(['http' => 'wrong_pid']);

        $readiness = app(RuntimeReadiness::class)->verify($this->prepared, $running);

        $this->assertSame(ServerReadiness::FAILED, $readiness->state);
        $this->assertSame('server_identity_mismatch', $readiness->failure);
        $this->assertStringContainsString(
            'it is no longer the server readiness is being established for',
            implode(' | ', $readiness->findings),
        );
    }

    public function test_an_unknown_primary_agent_is_refused_without_asking_the_runtime(): void
    {
        $running = $this->started($this->resolvedRuntime());
        $this->forgetTransportRecords();

        $readiness = app(RuntimeReadiness::class)->verify($this->prepared, $running, 'not-an-agent');

        $this->assertSame(ServerReadiness::FAILED, $readiness->state);
        $this->assertSame('unknown_primary_agent', $readiness->failure);
        $this->assertSame([], $this->transportRequests());
    }

    /*
    |--------------------------------------------------------------------------
    | What readiness may never do
    |--------------------------------------------------------------------------
    */

    public function test_it_makes_no_model_call_and_creates_no_session(): void
    {
        $this->verify($this->resolvedRuntime());

        $allowed = [
            '/api/info', '/api/provider', '/api/model', '/api/model/default', '/api/agent',
            '/api/agent/factory-primary', '/api/agent/factory-explorer', '/api/agent/factory-reviewer',
            '/api/config', '/api/mcp', '/api/integration', '/api/skill', '/api/command',
        ];

        $this->assertNotEmpty($this->transportRequests());

        foreach ($this->transportRequests() as $request) {
            $this->assertSame('GET', $request['method'], 'Readiness made a request that is not a read.');
            $this->assertContains($request['path'], $allowed, sprintf(
                'Readiness addressed [%s], which is not one of the read-only routes it may use.',
                $request['path'],
            ));
        }
    }

    public function test_it_discloses_no_credential_even_though_the_native_routes_resolve_one(): void
    {
        $readiness = $this->verify($this->resolvedRuntime());

        $reported = (string) json_encode([
            $readiness->describe(),
            $readiness->checks,
            $readiness->findings,
            (string) $readiness->refusal(),
        ]);

        $this->assertStringContainsString(self::RESOLVED_KEY, (string) json_encode($this->resolvedRuntime()));
        $this->assertStringNotContainsString(self::RESOLVED_KEY, $reported);
        $this->assertStringNotContainsString('apiKey', $reported);

        // Nor a digest of a body that carried one: a fingerprint of a
        // secret-bearing response is still derived from the secret.
        $this->assertStringNotContainsString(
            hash('sha256', (string) json_encode($this->resolvedRuntime()['/api/provider'])),
            $reported,
        );
        $this->assertDoesNotMatchRegularExpression('/\b[0-9a-f]{64}\b/', $reported);
    }

    public function test_it_starts_stops_and_reconfigures_nothing(): void
    {
        $running = $this->started($this->resolvedRuntime());
        $before = $this->containerProcesses();

        $this->containerCommands = [];

        app(RuntimeReadiness::class)->verify($this->prepared, $running);

        $this->assertSame(array_keys($before), array_keys($this->containerProcesses()));

        foreach ($this->containerCommands as $invocation) {
            $script = implode("\n", $invocation['command']);

            $this->assertStringNotContainsString('serve --hostname', $script);
            $this->assertStringNotContainsString('kill -', $script);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /**
     * The resolved providers of the baseline configuration, to be altered.
     *
     * @return array<int, array<string, mixed>>
     */
    private function providers(): array
    {
        return $this->resolved('/api/provider');
    }

    /**
     * The resolved models of the baseline configuration, keyed by model id.
     *
     * @return array<string, array<string, mixed>>
     */
    private function models(): array
    {
        $models = [];

        foreach ($this->resolved('/api/model') as $model) {
            $models[$model['id']] = $model;
        }

        return $models;
    }

    /**
     * What the baseline runtime answers on one route, unwrapped.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolved(string $route): array
    {
        return json_decode((string) $this->resolvedRuntime()[$route]['body'], true)['data'];
    }

    /**
     * Start a server answering one scripted runtime, and establish readiness.
     *
     * @param  array<string, mixed>  $responses
     */
    private function verify(array $responses): ServerReadiness
    {
        return app(RuntimeReadiness::class)->verify($this->prepared, $this->started($responses));
    }

    /**
     * One started server, with the runtime answers one test is about.
     *
     * The answers are scripted before the start, because a start probes
     * `/api/info` itself — deliberately left unscripted so that it keeps being
     * answered from the simulated process table and an identity mismatch stays
     * a thing a test can arrange.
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
