<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\NativeConfiguration;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use App\OpenCode\PolicyRules;
use App\OpenCode\PublishingGrant;
use App\OpenCode\RemoteWork;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Reading, validating and fingerprinting the administrator-owned native
 * OpenCode 2 configuration.
 *
 * Entirely host-side: no container, no Docker, no OpenCode and no provider is
 * involved in any of it. What is asserted is what the Factory establishes
 * *mechanically* before a document is allowed anywhere near a prepared
 * environment — and, as deliberately, that the shipped baseline and the
 * documented provider examples satisfy those requirements themselves.
 */
class NativeConfigurationTest extends TestCase
{
    use PreparesOpenCodeFixtures;

    protected function tearDown(): void
    {
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    private function configuration(): OpenCodeConfiguration
    {
        return app(OpenCodeConfiguration::class);
    }

    /*
    |--------------------------------------------------------------------------
    | The shipped documents
    |--------------------------------------------------------------------------
    */

    public function test_the_shipped_baseline_configuration_is_valid(): void
    {
        $configuration = $this->configuration()->approved();

        $this->assertSame(['deepseek'], $configuration->providerIds());
        $this->assertSame(['factory-primary', 'factory-explorer', 'factory-reviewer'], $configuration->agentIds());
        $this->assertSame(['factory-primary'], $configuration->agentIdsInMode('primary'));
        $this->assertSame(['factory-explorer', 'factory-reviewer'], $configuration->agentIdsInMode('subagent'));
        $this->assertSame('deepseek/deepseek-flash#non-thinking', $configuration->defaultModel());
        $this->assertSame('deepseek/deepseek-flash#non-thinking', $configuration->smallModel());
    }

    public function test_the_documented_provider_examples_are_valid_and_need_no_service_change(): void
    {
        config()->set('factory.opencode.configuration.path', resource_path('opencode/examples/providers.example.json'));

        // The one thing adding a provider takes: a credential mapping. No PHP
        // change, no adapter, no registry entry.
        config()->set('factory.opencode.credentials.FACTORY_ENGINEERING_INTERNAL_API_KEY', 'FACTORY_ENGINEERING_INTERNAL_API_KEY');

        $configuration = $this->configuration()->approved();

        $this->assertSame(
            ['deepseek', 'openrouter', 'anthropic', 'openai', 'internal'],
            $configuration->providerIds(),
        );
    }

    public function test_a_custom_compatible_provider_endpoint_is_configuration_only(): void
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
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'internal', 'effect' => 'allow'];

        config()->set('factory.opencode.credentials.FACTORY_ENGINEERING_INTERNAL_API_KEY', 'FACTORY_ENGINEERING_INTERNAL_API_KEY');
        $this->approveConfiguration($document);

        $this->assertSame(['deepseek', 'internal'], $this->configuration()->approved()->providerIds());
    }

    public function test_model_variants_are_native_configuration(): void
    {
        $document = $this->configurationWith('agent.factory-reviewer.model', 'deepseek/deepseek-flash#low');
        $this->approveConfiguration($document);

        $this->assertSame(
            'deepseek/deepseek-flash#low',
            $this->configuration()->approved()->modelForAgent('factory-reviewer'),
        );
    }

    public function test_a_variant_a_model_does_not_declare_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('agent.factory-reviewer.model', 'deepseek/deepseek-flash#extreme'));

        $this->assertFailsWith('unresolvable_model');
    }

    /*
    |--------------------------------------------------------------------------
    | Format
    |--------------------------------------------------------------------------
    */

    public function test_a_missing_configuration_is_reported_rather_than_invented(): void
    {
        config()->set('factory.opencode.configuration.path', '/nonexistent/opencode.json');

        $this->assertFailsWith('configuration_not_found');
    }

    public function test_jsonc_is_refused_rather_than_stripped_with_a_regular_expression(): void
    {
        $this->approveConfiguration(name: 'opencode.jsonc');

        $this->assertFailsWith('unsupported_configuration_format');
    }

    public function test_unreadable_json_is_refused(): void
    {
        $path = $this->approveConfiguration();
        file_put_contents($path, "{\n  // a comment\n}\n");

        $this->assertFailsWith('configuration_not_readable');
    }

    public function test_an_opencode_1_document_is_refused_rather_than_translated(): void
    {
        $document = $this->baselineConfiguration();
        $document['provider'] = $document['providers'];
        unset($document['providers']);

        $this->approveConfiguration($document);

        $this->assertFailsWith('unsupported_configuration_format');
    }

    public function test_silently_ignored_experimental_settings_are_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('experimental.something', true));

        $this->assertFailsWith('unsupported_configuration_format');
    }

    /*
    |--------------------------------------------------------------------------
    | Providers, models and agents
    |--------------------------------------------------------------------------
    */

    public function test_a_provider_with_no_models_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('providers.deepseek.models', []));

        $this->assertFailsWith('invalid_provider_configuration');
    }

    public function test_a_default_model_naming_an_undeclared_provider_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('model', 'mystery/model'));

        $this->assertFailsWith('unresolvable_model');
    }

    public function test_a_small_model_must_be_configured_explicitly(): void
    {
        $document = $this->baselineConfiguration();
        unset($document['small_model']);

        $this->approveConfiguration($document);

        $this->assertFailsWith('invalid_configuration');
    }

    public function test_an_internal_small_model_may_differ_from_the_engineering_model(): void
    {
        $this->approveConfiguration($this->configurationWith('small_model', 'deepseek/deepseek-flash#low'));

        $configuration = $this->configuration()->approved();

        $this->assertSame('deepseek/deepseek-flash#non-thinking', $configuration->defaultModel());
        $this->assertSame('deepseek/deepseek-flash#low', $configuration->smallModel());
    }

    public function test_a_configuration_with_no_primary_agent_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('agent.factory-primary.mode', 'subagent'));

        $this->assertFailsWith('invalid_configuration');
    }

    public function test_an_agent_in_an_unknown_mode_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('agent.factory-explorer.mode', 'supervisor'));

        $this->assertFailsWith('invalid_agent_configuration');
    }

    public function test_a_capability_the_runtime_silently_rejects_is_refused(): void
    {
        // Established against the real runtime: a model carrying "reasoning"
        // makes the whole provider fail to resolve, with no error anywhere.
        $this->approveConfiguration($this->configurationWith(
            'providers.deepseek.models.deepseek-flash.capabilities.reasoning',
            true,
        ));

        $this->assertFailsWith('unsupported_capability');
    }

    public function test_a_permission_action_the_runtime_silently_rejects_is_refused(): void
    {
        // Established the same way: an agent carrying "websearch" is dropped
        // entirely, so a rule written to restrict it removes it instead.
        $this->approveConfiguration($this->configurationWith(
            'agent.factory-primary.permission.websearch',
            ['*' => 'deny'],
        ));

        $this->assertFailsWith('unsupported_permission_action');
    }

    public function test_the_shipped_baseline_uses_only_supported_capabilities_and_permission_actions(): void
    {
        $document = $this->baselineConfiguration();

        foreach ($document['providers'] as $provider) {
            foreach ($provider['models'] as $model) {
                foreach (array_keys($model['capabilities'] ?? []) as $capability) {
                    $this->assertContains($capability, NativeConfiguration::MODEL_CAPABILITIES, $capability);
                }
            }
        }

        foreach ($document['agent'] as $agent) {
            foreach (array_keys($agent['permission'] ?? []) as $action) {
                $this->assertContains($action, NativeConfiguration::PERMISSION_ACTIONS, $action);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Mandatory policies
    |--------------------------------------------------------------------------
    */

    public function test_the_mandatory_policies_deny_by_default(): void
    {
        $policies = $this->configuration()->approved()->policies();

        foreach (NativeConfiguration::DENIED_BY_DEFAULT as $action) {
            $this->assertTrue($policies->denies($action, 'anything-at-all'), $action);
        }

        foreach (NativeConfiguration::DENIED_TOOL_USE as $resource) {
            $this->assertTrue($policies->denies('tool.use', $resource), $resource);
        }
    }

    public function test_an_approved_provider_is_allowed_and_an_unapproved_one_is_not(): void
    {
        $policies = $this->configuration()->approved()->policies();

        $this->assertTrue($policies->allows('provider.use', 'deepseek'));
        $this->assertTrue($policies->denies('provider.use', 'rogue'));
    }

    public function test_the_built_in_opencode_provider_is_denied_by_default(): void
    {
        $this->assertTrue($this->configuration()->approved()->policies()->denies('provider.use', 'opencode'));
    }

    public function test_a_configuration_that_does_not_deny_the_built_in_provider_is_refused(): void
    {
        $document = $this->baselineConfiguration();
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'opencode', 'effect' => 'allow'];

        $this->approveConfiguration($document);

        $this->assertFailsWith('missing_mandatory_policy');
    }

    public function test_the_built_in_provider_may_be_enabled_deliberately(): void
    {
        $document = $this->baselineConfiguration();

        $document['providers']['opencode'] = [
            'name' => 'OpenCode',
            'models' => ['free' => ['name' => 'Free tier', 'capabilities' => ['tools' => true]]],
        ];
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'opencode', 'effect' => 'allow'];

        $this->approveConfiguration($document);

        $this->assertSame(['deepseek', 'opencode'], $this->configuration()->approved()->providerIds());
    }

    public function test_a_declared_provider_with_no_allow_policy_is_refused(): void
    {
        $document = $this->baselineConfiguration();

        $document['providers']['extra'] = [
            'name' => 'Extra',
            'env' => ['FACTORY_ENGINEERING_OPENAI_API_KEY'],
            'models' => ['m' => ['name' => 'M']],
        ];

        $this->approveConfiguration($document);

        $this->assertFailsWith('unapproved_provider');
    }

    public function test_a_trailing_allow_all_policy_that_lifts_a_mandatory_deny_is_refused(): void
    {
        $document = $this->baselineConfiguration();
        $document['policies'][] = ['action' => 'provider.use', 'resource' => '*', 'effect' => 'allow'];

        $this->approveConfiguration($document);

        $this->assertFailsWith('missing_mandatory_policy');
    }

    public function test_denying_one_unapproved_resource_is_not_a_deny_by_default_policy(): void
    {
        // Denying a resource name nobody would ever approve says nothing about
        // the next resource an administrator did not think of. The required
        // restriction is a broad deny, and that is what is checked for.
        $document = $this->baselineConfiguration();

        $document['policies'] = array_values(array_map(
            fn (array $rule) => in_array($rule['action'], NativeConfiguration::DENIED_BY_DEFAULT, true)
                && $rule['resource'] === '*'
                    ? ['action' => $rule['action'], 'resource' => 'factory-unapproved-probe', 'effect' => 'deny']
                    : $rule,
            $document['policies'],
        ));

        // The narrow deny satisfies the question the old implementation asked.
        $this->approveConfiguration($document);
        $this->assertTrue(PolicyRules::fromDocument($document)->denies('provider.use', 'factory-unapproved-probe'));

        $this->assertFailsWith('missing_mandatory_policy');
    }

    public function test_a_deny_by_default_rule_is_required_for_every_mandatory_action(): void
    {
        foreach (NativeConfiguration::DENIED_BY_DEFAULT as $action) {
            $document = $this->baselineConfiguration();

            $document['policies'] = array_values(array_filter(
                $document['policies'],
                fn (array $rule) => ! ($rule['action'] === $action && $rule['resource'] === '*'),
            ));

            $this->approveConfiguration($document);

            try {
                $this->configuration()->approved();
                $this->fail(sprintf('A configuration with no deny-by-default rule for "%s" must be refused.', $action));
            } catch (OpenCodeException $e) {
                $this->assertSame('missing_mandatory_policy', $e->type, $action);
                $this->assertStringContainsString($action, $e->getMessage());
            }
        }
    }

    public function test_a_wildcard_exception_after_a_deny_by_default_rule_is_refused(): void
    {
        // Not broad enough to be caught as an allow-all, and broad enough to
        // enable a family of providers nobody enumerated.
        $document = $this->baselineConfiguration();
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'deep*', 'effect' => 'allow'];

        $this->approveConfiguration($document);

        $this->assertFailsWith('missing_mandatory_policy');
    }

    public function test_a_broad_rule_in_any_other_effect_after_a_deny_by_default_rule_is_refused(): void
    {
        foreach (['allow', 'ask'] as $effect) {
            $document = $this->baselineConfiguration();
            $document['policies'][] = ['action' => '*', 'resource' => '*', 'effect' => $effect];

            $this->approveConfiguration($document);

            try {
                $this->configuration()->approved();
                $this->fail(sprintf('A trailing broad "%s" rule must be refused.', $effect));
            } catch (OpenCodeException $e) {
                $this->assertSame('missing_mandatory_policy', $e->type, $effect);
            }
        }
    }

    public function test_exact_resource_exceptions_after_the_deny_by_default_rules_are_how_things_are_approved(): void
    {
        $document = $this->baselineConfiguration();

        $document['mcp'] = ['repository-tools' => ['type' => 'local', 'command' => ['/usr/local/bin/tools']]];
        $document['policies'][] = ['action' => 'mcp.use', 'resource' => 'repository-tools', 'effect' => 'allow'];

        $this->approveConfiguration($document);

        $policies = $this->configuration()->approved()->policies();

        $this->assertTrue($policies->allows('mcp.use', 'repository-tools'));
        $this->assertTrue($policies->denies('mcp.use', 'anything-else'));
    }

    public function test_a_narrower_deny_after_a_deny_by_default_rule_is_left_alone(): void
    {
        // It can only restrict further, so there is nothing to refuse.
        $document = $this->baselineConfiguration();
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'rogue*', 'effect' => 'deny'];

        $this->approveConfiguration($document);

        $this->assertTrue($this->configuration()->approved()->policies()->denies('provider.use', 'rogue-one'));
    }

    public function test_removing_a_mandatory_publishing_policy_is_refused(): void
    {
        $document = $this->baselineConfiguration();

        $document['policies'] = array_values(array_filter(
            $document['policies'],
            fn (array $rule) => $rule['resource'] !== 'shell:git push*',
        ));

        $this->approveConfiguration($document);

        $this->assertFailsWith('missing_mandatory_policy');
    }

    public function test_an_mcp_server_without_an_allowing_policy_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('mcp.something', ['type' => 'local']));

        $this->assertFailsWith('uncontrolled_integration');
    }

    /*
    |--------------------------------------------------------------------------
    | Permission ordering
    |--------------------------------------------------------------------------
    */

    public function test_permission_rules_are_last_match_wins(): void
    {
        // The footgun the feasibility study found the hard way, asserted as
        // behaviour rather than described in a comment.
        $this->assertSame('allow', PolicyRules::effectOfRules(
            ['git push *' => 'deny', '*' => 'allow'],
            'git push origin HEAD',
        ));

        $this->assertSame('deny', PolicyRules::effectOfRules(
            ['*' => 'allow', 'git push*' => 'deny'],
            'git push origin HEAD',
        ));
    }

    public function test_agent_permissions_that_resolve_a_mandatory_restriction_to_allow_are_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('agent.factory-primary.permission.shell', [
            'git push*' => 'deny',
            '*' => 'allow',
        ]));

        $this->assertFailsWith('permission_ordering');
    }

    public function test_mandatory_restrictions_survive_agent_permission_ordering(): void
    {
        // The policies are what enforce the restriction, and they cannot be
        // out-ordered by an agent's own rules — which is why the Factory puts
        // mandatory limits there and refuses the misordered agent rules above
        // as a configuration mistake rather than as a security control.
        $policies = $this->configuration()->approved()->policies();

        $this->assertSame('deny', $policies->effectFor('tool.use', 'shell:git push origin HEAD'));
        $this->assertSame('allow', PolicyRules::effectOfRules(
            ['git push*' => 'deny', '*' => 'allow'],
            'git push origin HEAD',
        ));
    }

    public function test_the_baseline_agent_permissions_are_ordered_so_the_denies_win(): void
    {
        $document = $this->baselineConfiguration();

        foreach ($document['agent'] as $id => $agent) {
            $shell = $agent['permission']['shell'];

            $this->assertSame('deny', PolicyRules::effectOfRules($shell, 'git push origin HEAD'), $id);
            $this->assertSame('deny', PolicyRules::effectOfRules($shell, 'gh pr create'), $id);
            $this->assertSame('allow', PolicyRules::effectOfRules($shell, 'php artisan test'), $id);
        }
    }

    public function test_the_baseline_permits_the_ordinary_engineering_operations(): void
    {
        $primary = $this->baselineConfiguration()['agent']['factory-primary']['permission'];

        $this->assertSame('allow', PolicyRules::effectOfRules($primary['read'], 'app/Models/User.php'));
        $this->assertSame('allow', PolicyRules::effectOfRules($primary['edit'], 'app/Models/User.php'));
        $this->assertSame('allow', PolicyRules::effectOfRules($primary['shell'], 'git commit -m x'));
        $this->assertSame('allow', PolicyRules::effectOfRules($primary['shell'], 'vendor/bin/pest'));
        $this->assertSame('allow', PolicyRules::effectOfRules($primary['subagent'], 'factory-explorer'));
        $this->assertSame('deny', PolicyRules::effectOfRules($primary['webfetch'], 'https://example.test'));
    }

    /*
    |--------------------------------------------------------------------------
    | Credentials in configuration
    |--------------------------------------------------------------------------
    */

    public function test_a_prohibited_credential_name_is_refused(): void
    {
        foreach (['OPENAI_API_KEY', 'ANTHROPIC_API_KEY', 'APP_KEY', 'GH_TOKEN'] as $name) {
            $document = $this->configurationWith('providers.deepseek.env', [$name]);
            $document['providers']['deepseek']['settings']['apiKey'] = '{env:'.$name.'}';

            $this->approveConfiguration($document);

            $this->assertFailsWith('unpermitted_credential');
        }
    }

    public function test_an_unmapped_engineering_credential_name_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('providers.deepseek.env', ['FACTORY_ENGINEERING_UNMAPPED_KEY']));

        $this->assertFailsWith('unpermitted_credential');
    }

    public function test_a_literal_credential_in_a_credential_field_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith('providers.deepseek.settings.apiKey', 'sk-not-a-reference'));

        $this->assertFailsWith('literal_credential');
    }

    public function test_a_credential_shaped_value_anywhere_is_refused(): void
    {
        $this->approveConfiguration($this->configurationWith(
            'agent.factory-primary.prompt',
            'Use the key sk-ant-api03-0123456789abcdefghijklmnop if you need it.',
        ));

        $this->assertFailsWith('literal_credential');
    }

    public function test_an_invalid_credential_mapping_is_refused(): void
    {
        config()->set('factory.opencode.credentials', ['PATH' => 'PATH']);

        $this->assertFailsWith('invalid_credential_mapping');
    }

    public function test_a_credential_mapping_may_not_name_a_runtime_control_variable(): void
    {
        config()->set('factory.opencode.credentials', ['OPENCODE_API_KEY' => 'OPENCODE_API_KEY']);

        $this->assertFailsWith('invalid_credential_mapping');
    }

    public function test_a_credential_mapping_may_not_read_from_an_unrelated_factory_secret(): void
    {
        // A mapping is two names, and constraining only the destination left
        // the host side open: this one would have forwarded the Factory's own
        // application key into an engineering runtime under a name that looks
        // like a provider credential.
        config()->set('factory.opencode.credentials', ['FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'APP_KEY']);

        $this->assertFailsWith('invalid_credential_mapping');
    }

    public function test_a_credential_mapping_may_not_read_from_a_prohibited_or_control_variable(): void
    {
        foreach ([
            'APP_KEY', 'FACTORY_INTAKE_TOKEN', 'DB_PASSWORD', 'DATABASE_URL', 'GH_TOKEN', 'GITHUB_TOKEN',
            'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'AWS_SECRET_ACCESS_KEY', 'SSH_AUTH_SOCK',
            'OPENCODE_SERVER_PASSWORD', 'OPENCODE_CONFIG_CONTENT', 'PATH', 'HOME',
        ] as $source) {
            config()->set('factory.opencode.credentials', ['FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => $source]);

            try {
                $this->configuration()->credentialMappings();
                $this->fail(sprintf('A mapping reading from [%s] must be refused.', $source));
            } catch (OpenCodeException $e) {
                $this->assertSame('invalid_credential_mapping', $e->type, $source);
            }
        }
    }

    public function test_a_credential_mapping_may_still_rename_within_the_engineering_namespace(): void
    {
        // Which is the whole of what the host side is for: an operator whose
        // secret store uses different names renames within the namespace.
        config()->set('factory.opencode.credentials', [
            'FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'FACTORY_ENGINEERING_VAULT_SLOT_ONE',
        ]);

        $this->assertSame(
            ['FACTORY_ENGINEERING_DEEPSEEK_API_KEY' => 'FACTORY_ENGINEERING_VAULT_SLOT_ONE'],
            $this->configuration()->credentialMappings(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fingerprints
    |--------------------------------------------------------------------------
    */

    public function test_the_same_configuration_fingerprints_identically(): void
    {
        $service = $this->configuration();

        $this->assertSame(
            $service->fingerprintOf($service->approved()),
            $service->fingerprintOf($service->approved()),
        );
    }

    public function test_reformatting_a_configuration_does_not_change_its_fingerprint(): void
    {
        $service = $this->configuration();
        $before = $service->fingerprintOf($service->approved());

        $path = $this->approveConfiguration();
        file_put_contents($path, (string) json_encode($this->baselineConfiguration()));

        $this->assertSame($before, $service->fingerprintOf($service->approved()));
    }

    public function test_changing_what_influences_engineering_behaviour_changes_the_fingerprint(): void
    {
        $service = $this->configuration();
        $baseline = $service->fingerprintOf($service->approved());

        $changes = [
            'a model price' => ['providers.deepseek.models.deepseek-flash.cost.input', 9.99],
            'a provider endpoint' => ['providers.deepseek.settings.baseURL', 'https://api.deepseek.com/v2'],
            'the default model' => ['model', 'deepseek/deepseek-flash#high'],
            'the small model' => ['small_model', 'deepseek/deepseek-flash#high'],
            'an agent instruction' => ['agent.factory-primary.prompt', 'Something else entirely.'],
            'an agent model' => ['agent.factory-explorer.model', 'deepseek/deepseek-flash#high'],
            'an agent permission' => ['agent.factory-primary.permission.edit', ['*' => 'deny']],
            'a model limit' => ['providers.deepseek.models.deepseek-flash.limit.context', 64000],
        ];

        foreach ($changes as $what => [$key, $value]) {
            $this->approveConfiguration($this->configurationWith($key, $value));

            $this->assertNotSame($baseline, $service->fingerprintOf($service->approved()), $what);
        }
    }

    public function test_reordering_policies_changes_the_fingerprint(): void
    {
        $service = $this->configuration();
        $baseline = $service->fingerprintOf($service->approved());

        $document = $this->baselineConfiguration();

        // Two rules that happen to be independent, swapped. The Factory does
        // not canonicalise the rule list, because ordering is semantically
        // significant — last match wins — and a fingerprint that survived a
        // reorder would be a fingerprint that survives a change in meaning.
        [$document['policies'][1], $document['policies'][2]] = [$document['policies'][2], $document['policies'][1]];

        $this->approveConfiguration($document);

        $this->assertNotSame($baseline, $service->fingerprintOf($service->approved()));
    }

    public function test_reordering_agent_permission_rules_changes_the_fingerprint(): void
    {
        $service = $this->configuration();
        $baseline = $service->fingerprintOf($service->approved());

        $this->approveConfiguration($this->configurationWith('agent.factory-explorer.permission.shell', [
            '*' => 'allow',
            'gh*' => 'deny',
            'git push*' => 'deny',
            'git remote*' => 'deny',
        ]));

        $this->assertNotSame($baseline, $service->fingerprintOf($service->approved()));
    }

    public function test_rotating_a_credential_does_not_change_the_fingerprint(): void
    {
        $service = $this->configuration();

        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = 'synthetic-canary-one';
        $before = $service->fingerprintOf($service->approved());

        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = 'synthetic-canary-two';
        $after = $service->fingerprintOf($service->approved());

        unset($_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY']);

        $this->assertSame($before, $after);
    }

    public function test_no_credential_value_can_reach_a_fingerprint(): void
    {
        $service = $this->configuration();
        $configuration = $service->approved();

        $_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY'] = 'synthetic-canary-value';

        $this->assertStringNotContainsString('synthetic-canary-value', $configuration->canonical());
        $this->assertStringNotContainsString(
            hash('sha256', 'synthetic-canary-value'),
            $service->fingerprintOf($configuration),
        );

        unset($_SERVER['FACTORY_ENGINEERING_DEEPSEEK_API_KEY']);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function assertFailsWith(string $type): void
    {
        try {
            $this->configuration()->approved();
        } catch (OpenCodeException $e) {
            $this->assertSame($type, $e->type, $e->getMessage());
            $this->assertSame('configuration', $e->phase);

            return;
        }

        $this->fail('The configuration was accepted; ['.$type.'] was expected.');
    }

    /*
    |--------------------------------------------------------------------------
    | Permitting one invocation to publish
    |--------------------------------------------------------------------------
    */

    public function test_publishing_adds_its_exceptions_last_and_to_the_selected_agent_alone(): void
    {
        $this->approveConfiguration();
        $ordinary = json_decode($this->configuration()->approved()->canonical(), true);
        $push = 'git push https://github.com/acme/widgets.git refs/heads/factory/A:refs/heads/factory/A';
        $pullRequest = 'gh pr create --repo acme/widgets --base main --head factory/A --title *';

        $permitted = $this->configuration()->approved($this->grant(), 'factory-primary')->canonical();
        $permitted = json_decode($permitted, true);

        // The last matching rule wins, so nothing the administrator denied is
        // removed and nothing may follow the exceptions.
        $this->assertSame([...$ordinary['policies'],
            ['action' => 'tool.use', 'resource' => 'shell:'.$push, 'effect' => 'allow'],
            ['action' => 'tool.use', 'resource' => 'shell:'.$pullRequest, 'effect' => 'allow'],
        ], $permitted['policies']);
        $this->assertSame(
            $ordinary['agent']['factory-primary']['permission']['shell'] + [$push => 'allow', $pullRequest => 'allow'],
            $permitted['agent']['factory-primary']['permission']['shell'],
        );
        $this->assertStringContainsString($push, $permitted['agent']['factory-primary']['prompt']);
        $this->assertSame($ordinary['agent']['factory-explorer'], $permitted['agent']['factory-explorer']);
        $this->assertSame($ordinary['agent']['factory-reviewer'], $permitted['agent']['factory-reviewer']);
        $this->assertStringNotContainsString('a-synthetic-token', (string) json_encode($permitted));
    }

    public function test_only_a_primary_agent_can_be_permitted_to_publish(): void
    {
        $this->approveConfiguration();

        $this->expectException(OpenCodeException::class);

        $this->configuration()->approved($this->grant(), 'factory-explorer');
    }

    private function grant(): PublishingGrant
    {
        return new PublishingGrant(
            repositoryId: '01repository',
            repository: 'acme/widgets',
            cloneUrl: 'https://github.com/acme/widgets.git',
            branch: 'factory/A',
            base: 'main',
            token: 'a-synthetic-token',
            before: new RemoteWork,
        );
    }
}
