<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\Workspaces\DevContainers;
use App\Workspaces\PreparedWorkspace;
use App\Workspaces\Workspace;
use App\Workspaces\WorkspaceException;
use Tests\Concerns\PreparesDevContainerFixtures;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Selecting engineering credentials, and delivering them to one invocation.
 *
 * The credentials here are synthetic canaries and nothing else: no provider is
 * contacted, no model is invoked, no server is started, and no real key exists
 * anywhere in the suite. What is asserted is where a value goes and — far more
 * importantly — every place it must not go: a command line, a configuration
 * file, a fingerprint, a diagnostic, or a container that did not ask for it.
 */
class EngineeringCredentialsTest extends TestCase
{
    use PreparesDevContainerFixtures, PreparesOpenCodeFixtures;

    private const CANARY = 'synthetic-canary-deepseek-7f3a';

    private Workspace $workspace;

    private PreparedWorkspace $prepared;

    protected function setUp(): void
    {
        parent::setUp();

        $archive = $this->releaseArchive('the-executable');

        $this->workspace = $this->prepareWorkspaceFixture();
        $this->writeDevContainerDefinition($this->workspace);

        $this->approveRelease(['linux-arm64' => $archive]);
        $this->fakeDownload($archive);
        $this->fakeContainer();

        $this->fakeDevContainerTooling($this->workspace, [
            'docker' => fn (array $arguments) => $this->answerContainer($arguments),
        ]);

        $this->prepared = (new DevContainers)->provision($this->workspace);

        $this->invocations = [];
        $this->containerCommands = [];
    }

    protected function tearDown(): void
    {
        foreach (array_keys($_SERVER) as $name) {
            if (str_starts_with((string) $name, 'FACTORY_ENGINEERING_')) {
                unset($_SERVER[$name]);
            }
        }

        $this->discardDevContainerFixtures();
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    private function configuration(): OpenCodeConfiguration
    {
        return app(OpenCodeConfiguration::class);
    }

    private function supply(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
    }

    /*
    |--------------------------------------------------------------------------
    | Selection
    |--------------------------------------------------------------------------
    */

    public function test_it_resolves_the_credentials_the_selected_configuration_needs(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $credentials = $this->configuration()->credentialsFor('factory-primary');

        $this->assertSame(['deepseek'], $credentials->providers);
        $this->assertSame(['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'], $credentials->names);
        $this->assertSame([], $credentials->missing);
        $this->assertTrue($credentials->complete());
    }

    public function test_it_accounts_for_subagent_and_small_model_providers_not_only_the_primary_one(): void
    {
        $this->approveConfiguration($this->multiProviderConfiguration());

        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);
        $this->supply('FACTORY_ENGINEERING_ANTHROPIC_API_KEY', 'synthetic-canary-anthropic');
        $this->supply('FACTORY_ENGINEERING_OPENAI_API_KEY', 'synthetic-canary-openai');

        $credentials = $this->configuration()->credentialsFor('factory-primary');

        // deepseek is the primary agent's; anthropic is a subagent's — which
        // a nested subagent can reach too; openai is the small model OpenCode
        // uses internally for title generation. All three are needed, and the
        // primary agent's model alone would have found one of them.
        $this->assertEqualsCanonicalizing(['deepseek', 'anthropic', 'openai'], $credentials->providers);
        $this->assertSame([], $credentials->missing);
    }

    public function test_a_provider_no_agent_can_reach_needs_no_credential(): void
    {
        $document = $this->multiProviderConfiguration();

        // Declared and approved, but nothing selects it.
        $document['providers']['openrouter'] = [
            'name' => 'OpenRouter',
            'env' => ['FACTORY_ENGINEERING_OPENROUTER_API_KEY'],
            'settings' => ['apiKey' => '{env:FACTORY_ENGINEERING_OPENROUTER_API_KEY}'],
            'models' => ['some/model' => ['name' => 'Some model', 'capabilities' => ['tools' => true]]],
        ];
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'openrouter', 'effect' => 'allow'];

        $this->approveConfiguration($document);

        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);
        $this->supply('FACTORY_ENGINEERING_ANTHROPIC_API_KEY', 'synthetic-canary-anthropic');
        $this->supply('FACTORY_ENGINEERING_OPENAI_API_KEY', 'synthetic-canary-openai');

        $credentials = $this->configuration()->credentialsFor('factory-primary');

        $this->assertNotContains('openrouter', $credentials->providers);
        $this->assertNotContains('FACTORY_ENGINEERING_OPENROUTER_API_KEY', $credentials->names);
        $this->assertTrue($credentials->complete());
    }

    public function test_an_explicit_approved_provider_set_confirms_the_required_one(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $credentials = $this->configuration()->credentialsFor('factory-primary', ['deepseek']);

        $this->assertSame(['deepseek'], $credentials->providers);
        $this->assertTrue($credentials->complete());
    }

    public function test_an_approved_provider_set_may_be_wider_than_the_invocation_needs(): void
    {
        // Approving more than one invocation reaches is an administrator's
        // business; what is resolved is still only what it reaches. Here the
        // primary agent and its subagents all run on deepseek, and openai is
        // only OpenCode's internal small model.
        $document = $this->multiProviderConfiguration();
        $document['agent']['factory-reviewer']['model'] = 'deepseek/deepseek-flash';

        $this->approveConfiguration($document);

        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);
        $this->supply('FACTORY_ENGINEERING_ANTHROPIC_API_KEY', 'synthetic-canary-anthropic');
        $this->supply('FACTORY_ENGINEERING_OPENAI_API_KEY', 'synthetic-canary-openai');

        // Every declared provider, where this invocation reaches three of them.
        $credentials = $this->configuration()->credentialsFor(
            'factory-primary',
            ['deepseek', 'anthropic', 'openai'],
        );

        $this->assertEqualsCanonicalizing(['deepseek', 'openai'], $credentials->providers);
        $this->assertNotContains('anthropic', $credentials->providers);
        $this->assertTrue($credentials->complete());
    }

    public function test_an_approved_provider_set_excluding_a_required_provider_is_refused(): void
    {
        // The selection used to be intersected with what the configuration
        // requires, which reported an apparently complete set of credentials
        // for an invocation that cannot run: anthropic is a reachable
        // subagent's provider and openai is the small model OpenCode uses
        // internally, and neither is optional.
        $this->approveConfiguration($this->multiProviderConfiguration());
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        try {
            $this->configuration()->credentialsFor('factory-primary', ['deepseek']);
            $this->fail('An inconsistent provider selection must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('inconsistent_provider_selection', $e->type);
            $this->assertStringContainsString('anthropic', $e->getMessage());
            $this->assertStringContainsString('openai', $e->getMessage());
        }
    }

    public function test_an_approved_provider_set_excluding_the_internal_small_model_provider_is_refused(): void
    {
        $document = $this->multiProviderConfiguration();

        // The primary agent and every subagent run on deepseek; only
        // OpenCode's own title generation needs openai.
        $document['agent']['factory-reviewer']['model'] = 'deepseek/deepseek-flash';

        $this->approveConfiguration($document);
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        try {
            $this->configuration()->credentialsFor('factory-primary', ['deepseek']);
            $this->fail('A selection excluding the internal small model provider must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('inconsistent_provider_selection', $e->type);
            $this->assertStringContainsString('openai', $e->getMessage());
        }
    }

    public function test_an_inconsistent_selection_fails_before_any_container_command(): void
    {
        $this->approveConfiguration($this->multiProviderConfiguration());
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        try {
            $this->configuration()->environmentFor('factory-primary', ['deepseek']);
        } catch (OpenCodeException $e) {
            $this->assertSame('inconsistent_provider_selection', $e->type);
            $this->assertSame([], $this->containerCommands);

            return;
        }

        $this->fail('An environment was constructed from an inconsistent provider selection.');
    }

    public function test_an_unknown_primary_agent_is_refused(): void
    {
        try {
            $this->configuration()->credentialsFor('factory-impostor');
            $this->fail('An unknown primary agent must be refused.');
        } catch (OpenCodeException $e) {
            $this->assertSame('unknown_primary_agent', $e->type);
            $this->assertStringContainsString('factory-primary', $e->getMessage());
        }
    }

    public function test_a_subagent_may_not_be_selected_as_the_primary_agent(): void
    {
        // It is declared, and it is still not something an invocation runs as.
        $this->assertContains('factory-explorer', $this->configuration()->approved()->agentIds());

        try {
            $this->configuration()->credentialsFor('factory-explorer');
            $this->fail('A subagent must not be selected as the primary agent.');
        } catch (OpenCodeException $e) {
            $this->assertSame('unknown_primary_agent', $e->type);
        }
    }

    public function test_an_approved_provider_set_naming_an_undeclared_provider_is_refused(): void
    {
        $this->expectExceptionObject(OpenCodeException::unapprovedProvider('mystery'));

        $this->configuration()->credentialsFor('factory-primary', ['mystery']);
    }

    public function test_a_missing_required_credential_fails_before_anything_executes(): void
    {
        try {
            $this->configuration()->environmentFor('factory-primary');
        } catch (OpenCodeException $e) {
            $this->assertSame('missing_credentials', $e->type);
            $this->assertStringContainsString('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', $e->getMessage());
            $this->assertSame([], $this->commandsAs('vscode'));

            return;
        }

        $this->fail('An environment was constructed without the credential it needs.');
    }

    public function test_adding_a_credential_mapping_needs_no_service_change(): void
    {
        $document = $this->baselineConfiguration();

        $document['providers']['internal'] = [
            'name' => 'Internal gateway',
            'env' => ['FACTORY_ENGINEERING_INTERNAL_API_KEY'],
            'package' => '@opencode/ai/providers/openai-compatible',
            'settings' => [
                'baseURL' => 'https://ai.example.internal/v1',
                'apiKey' => '{env:FACTORY_ENGINEERING_INTERNAL_API_KEY}',
            ],
            'models' => ['coder' => ['name' => 'Coder', 'capabilities' => ['tools' => true]]],
        ];
        $document['agent']['factory-explorer']['model'] = 'internal/coder';
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'internal', 'effect' => 'allow'];

        $this->approveConfiguration($document);
        config()->set('factory.opencode.credentials.FACTORY_ENGINEERING_INTERNAL_API_KEY', 'FACTORY_ENGINEERING_INTERNAL_API_KEY');

        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);
        $this->supply('FACTORY_ENGINEERING_INTERNAL_API_KEY', 'synthetic-canary-internal');

        $credentials = $this->configuration()->credentialsFor('factory-primary');

        $this->assertEqualsCanonicalizing(['deepseek', 'internal'], $credentials->providers);
        $this->assertTrue($credentials->complete());
    }

    public function test_a_credential_mapping_may_read_from_a_differently_named_host_variable(): void
    {
        config()->set('factory.opencode.credentials.FACTORY_ENGINEERING_DEEPSEEK_API_KEY', 'FACTORY_ENGINEERING_VAULT_SLOT_ONE');
        $this->supply('FACTORY_ENGINEERING_VAULT_SLOT_ONE', self::CANARY);

        $credentials = $this->configuration()->credentialsFor('factory-primary');

        $this->assertTrue($credentials->complete());
        $this->assertSame([self::CANARY], array_values($credentials->variables()));
    }

    /*
    |--------------------------------------------------------------------------
    | What the environment contains
    |--------------------------------------------------------------------------
    */

    public function test_the_invocation_environment_isolates_native_state_and_configuration(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $environment = $this->configuration()->environmentFor('factory-primary');

        $this->assertSame('/opt/factory/state/opencode/home', $environment->settings['HOME']);
        $this->assertSame('/opt/factory/state/opencode/data', $environment->settings['XDG_DATA_HOME']);
        $this->assertSame('1', $environment->settings['OPENCODE_DISABLE_PROJECT_CONFIG']);
        $this->assertSame('1', $environment->settings['OPENCODE_DISABLE_AUTOUPDATE']);

        $this->assertStringNotContainsString(
            $this->prepared->containerWorkspaceFolder,
            implode(' ', $environment->settings),
        );
    }

    public function test_conflicting_and_ambient_variables_are_neutralised(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $cleared = $this->configuration()->environmentFor('factory-primary')->cleared;

        foreach ([
            'OPENCODE_CONFIG', 'OPENCODE_CONFIG_CONTENT', 'OPENCODE_CONFIG_DIR', 'OPENCODE_DB',
            'OPENCODE_SERVER_PASSWORD', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'DEEPSEEK_API_KEY',
            'GH_TOKEN', 'GITHUB_TOKEN',
        ] as $name) {
            $this->assertContains($name, $cleared, $name);
        }
    }

    public function test_a_credential_mapping_cannot_overwrite_a_control_variable(): void
    {
        config()->set('factory.opencode.credentials.FACTORY_ENGINEERING_HOME', 'FACTORY_ENGINEERING_HOME');
        $this->supply('FACTORY_ENGINEERING_HOME', '/somewhere/else');
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $variables = $this->configuration()->environmentFor('factory-primary')->variables();

        // The prefix requirement makes a collision impossible by
        // construction, and variables() asserts it rather than trusting it. A
        // mapping nothing refers to is never delivered at all.
        $this->assertSame('/opt/factory/state/opencode/home', $variables['HOME']);
        $this->assertArrayNotHasKey('FACTORY_ENGINEERING_HOME', $variables);
    }

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    */

    public function test_a_credential_is_delivered_by_name_and_never_in_an_argument(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $configuration = $this->configuration();
        $environment = $configuration->environmentFor('factory-primary');

        $configuration->executeWithEnvironment($this->prepared, ['printenv', 'FACTORY_ENGINEERING_DEEPSEEK_API_KEY'], $environment);

        $invocation = $this->invocationContaining("'docker' 'exec'");

        // The bare "--env NAME" form: the name is an argument, the value is
        // not, and the value travels in the Docker client's own environment.
        $this->assertContains('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', $invocation['arguments']);
        $this->assertStringNotContainsString(self::CANARY, $invocation['command']);
        $this->assertSame(self::CANARY, $invocation['environment']['FACTORY_ENGINEERING_DEEPSEEK_API_KEY']);

        // Non-secret settings are delivered inline, deliberately: a variable
        // the Docker client itself reads cannot come from the client's own
        // environment. Nothing inline is a credential.
        foreach ($invocation['arguments'] as $argument) {
            if (str_contains((string) $argument, '=')) {
                [$name] = explode('=', (string) $argument, 2);

                $this->assertArrayHasKey($name, $environment->settings, $name.' is delivered inline');
                $this->assertArrayNotHasKey($name, $environment->secrets());
            }
        }

        // And the credential itself is named, never written.
        $this->assertNotContains(
            'FACTORY_ENGINEERING_DEEPSEEK_API_KEY='.self::CANARY,
            $invocation['arguments'],
        );
    }

    public function test_cleared_variables_are_unset_rather_than_blanked(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        // A Factory host that happens to hold one of the prohibited names.
        $_SERVER['ANTHROPIC_API_KEY'] = 'the-factory-qualification-key';

        try {
            $configuration = $this->configuration();

            $configuration->executeWithEnvironment(
                $this->prepared,
                ['printenv'],
                $configuration->environmentFor('factory-primary'),
            );

            $invocation = $this->invocationContaining("'docker' 'exec'");

            // Removed from the container command's environment, not blanked:
            // an empty value is not the absence of a value, and v2.7.0 proved
            // the difference matters.
            $this->assertSame(
                ['env', '-u', 'OPENCODE_CONFIG'],
                array_slice($this->commandAfterContainerId($invocation['arguments']), 0, 3),
            );
            $this->assertContains('ANTHROPIC_API_KEY', $invocation['arguments']);

            // And nothing about a cleared name travels in this process's own
            // environment, so no host value can go with it.
            $this->assertFalse($invocation['environment']['ANTHROPIC_API_KEY']);
            $this->assertStringNotContainsString('the-factory-qualification-key', $invocation['command']);
            $this->assertNotContains('the-factory-qualification-key', $invocation['environment']);
        } finally {
            unset($_SERVER['ANTHROPIC_API_KEY']);
        }
    }

    public function test_unrelated_factory_credentials_are_not_forwarded(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $secrets = [
            'APP_KEY' => 'base64:the-application-key',
            'FACTORY_INTAKE_TOKEN' => 'the-intake-token',
            'DB_PASSWORD' => 'the-database-password',
            'AI_OPENAI_API_KEY' => 'the-qualification-key',
            'GH_TOKEN' => 'the-repository-pat',
        ];

        foreach ($secrets as $name => $value) {
            $_SERVER[$name] = $value;
        }

        try {
            $configuration = $this->configuration();

            $configuration->executeWithEnvironment(
                $this->prepared,
                ['printenv'],
                $configuration->environmentFor('factory-primary'),
            );

            $invocation = $this->invocationContaining("'docker' 'exec'");

            foreach ($secrets as $name => $value) {
                $this->assertNotContains($value, $invocation['environment'], $name);
                $this->assertStringNotContainsString($value, $invocation['command'], $name);
            }
        } finally {
            foreach (array_keys($secrets) as $name) {
                unset($_SERVER[$name]);
            }
        }
    }

    public function test_the_prohibited_names_are_still_refused_as_forwarded_variables(): void
    {
        // The dev container tooling's permanent prohibition is not relaxed to
        // accommodate engineering credentials: these names can be neutralised,
        // never forwarded.
        $this->expectException(WorkspaceException::class);

        (new DevContainers)->executeAsDevelopmentUser($this->prepared, ['true'], ['ANTHROPIC_API_KEY' => 'anything']);
    }

    public function test_an_essential_variable_cannot_be_cleared(): void
    {
        $this->expectException(WorkspaceException::class);

        (new DevContainers)->executeAsDevelopmentUser($this->prepared, ['true'], [], null, ['PATH']);
    }

    /*
    |--------------------------------------------------------------------------
    | What a credential never reaches
    |--------------------------------------------------------------------------
    */

    public function test_credentials_are_absent_from_diagnostics(): void
    {
        $this->supply('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', self::CANARY);

        $environment = $this->configuration()->environmentFor('factory-primary');

        $rendered = print_r($environment->describe(), true)
            .print_r($environment->credentials->describe(), true)
            .var_export($environment->__debugInfo(), true)
            .print_r($environment->credentials->__debugInfo(), true);

        $this->assertStringNotContainsString(self::CANARY, $rendered);
        $this->assertStringContainsString('FACTORY_ENGINEERING_DEEPSEEK_API_KEY', $rendered);
        $this->assertStringContainsString('present', $rendered);
    }

    public function test_an_absent_credential_is_reported_as_absent_and_never_guessed(): void
    {
        $described = $this->configuration()->credentialsFor('factory-primary')->describe();

        $this->assertSame(['FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'absent'], $described);
    }

    /** Everything after the container identifier: the command itself. */
    private function commandAfterContainerId(array $arguments): array
    {
        foreach ($arguments as $index => $argument) {
            if (preg_match('/^[0-9a-f]{64}$/', (string) $argument) === 1) {
                return array_values(array_slice($arguments, $index + 1));
            }
        }

        return [];
    }

    /**
     * A configuration whose primary agent, a subagent and the small model all
     * use different providers.
     */
    private function multiProviderConfiguration(): array
    {
        $document = $this->baselineConfiguration();

        $document['providers']['anthropic'] = [
            'name' => 'Anthropic',
            'env' => ['FACTORY_ENGINEERING_ANTHROPIC_API_KEY'],
            'settings' => ['apiKey' => '{env:FACTORY_ENGINEERING_ANTHROPIC_API_KEY}'],
            'models' => ['claude-sonnet-4-5' => ['name' => 'Claude Sonnet 4.5', 'capabilities' => ['tools' => true]]],
        ];

        $document['providers']['openai'] = [
            'name' => 'OpenAI',
            'env' => ['FACTORY_ENGINEERING_OPENAI_API_KEY'],
            'settings' => ['apiKey' => '{env:FACTORY_ENGINEERING_OPENAI_API_KEY}'],
            'models' => ['gpt-4.1-mini' => ['name' => 'GPT-4.1 mini', 'capabilities' => ['tools' => false]]],
        ];

        $document['agent']['factory-reviewer']['model'] = 'anthropic/claude-sonnet-4-5';
        $document['small_model'] = 'openai/gpt-4.1-mini';

        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'anthropic', 'effect' => 'allow'];
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'openai', 'effect' => 'allow'];

        return $document;
    }
}
