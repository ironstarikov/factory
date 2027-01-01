<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\EngineeringSelection;
use App\OpenCode\OpenCodeConfiguration;
use App\OpenCode\OpenCodeException;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Which agent, model and variant an invocation is allowed to select.
 *
 * The authority under test is the administrator's own document — the real
 * shipped one, not a miniature of it — and the single most important thing
 * these tests establish is a negative: a model the *runtime* resolved from a
 * provider's own catalogue is not an authorised model. The readiness milestone
 * measured declaring `deepseek` and watching the runtime resolve
 * `deepseek-v4-pro` beside the configured model, so a selection validated
 * against the runtime would let an invocation reach anything the provider
 * happens to sell.
 */
class EngineeringSelectionTest extends TestCase
{
    use PreparesOpenCodeFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->approveConfiguration();
    }

    protected function tearDown(): void
    {
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | What is authorised
    |--------------------------------------------------------------------------
    */

    public function test_it_authorises_a_configured_primary_agent_on_its_own_configured_model(): void
    {
        $selection = $this->authorise('factory-primary');

        $this->assertSame('factory-primary', $selection->agent);
        $this->assertSame('deepseek', $selection->provider);
        $this->assertSame('deepseek-flash', $selection->model);
        $this->assertSame('non-thinking', $selection->variant);
        $this->assertSame('deepseek/deepseek-flash#non-thinking', $selection->qualified());
        $this->assertFalse($selection->explicitModel);
    }

    public function test_it_authorises_an_explicitly_named_model(): void
    {
        $selection = $this->authorise('factory-primary', 'deepseek/deepseek-flash');

        $this->assertSame('deepseek-flash', $selection->model);
        $this->assertNull($selection->variant);
        $this->assertTrue($selection->explicitModel);
    }

    public function test_it_authorises_a_declared_variant_named_separately(): void
    {
        $selection = $this->authorise('factory-primary', 'deepseek/deepseek-flash', 'high');

        $this->assertSame('high', $selection->variant);
        $this->assertSame('deepseek/deepseek-flash#high', $selection->qualified());
        $this->assertSame('deepseek/deepseek-flash', $selection->reference());
    }

    public function test_it_authorises_a_declared_variant_written_into_the_reference(): void
    {
        $selection = $this->authorise('factory-primary', 'deepseek/deepseek-flash#low');

        $this->assertSame('low', $selection->variant);
    }

    public function test_it_accepts_the_same_variant_written_both_ways(): void
    {
        $selection = $this->authorise('factory-primary', 'deepseek/deepseek-flash#high', 'high');

        $this->assertSame('high', $selection->variant);
    }

    public function test_it_expresses_the_model_in_the_shape_the_native_api_requires(): void
    {
        // Model.Ref is {"id","providerID"} — never "modelID", despite modelID
        // appearing in the model objects the runtime hands back.
        $this->assertSame(
            ['providerID' => 'deepseek', 'id' => 'deepseek-flash', 'variant' => 'high'],
            $this->authorise('factory-primary', 'deepseek/deepseek-flash#high')->nativeModel(),
        );

        $this->assertSame(
            ['providerID' => 'deepseek', 'id' => 'deepseek-flash'],
            $this->authorise('factory-primary', 'deepseek/deepseek-flash')->nativeModel(),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | What is refused
    |--------------------------------------------------------------------------
    */

    public function test_it_refuses_an_agent_the_configuration_does_not_declare(): void
    {
        $this->assertRefusal('unknown_primary_agent', fn () => $this->authorise('nobody'));
    }

    public function test_it_refuses_a_subagent_as_a_primary_agent(): void
    {
        // factory-explorer is declared, in subagent mode. Native subagent
        // behaviour is preserved by leaving subagents to the runtime, not by
        // letting an invocation drive one directly.
        $this->assertRefusal('unknown_primary_agent', fn () => $this->authorise('factory-explorer'));
    }

    public function test_it_refuses_a_model_the_configuration_does_not_declare(): void
    {
        // The decisive case: a real model of a declared provider, which a
        // running runtime would resolve from the provider's own catalogue, and
        // which no administrator wrote down.
        $this->assertRefusal(
            'unauthorised_model',
            fn () => $this->authorise('factory-primary', 'deepseek/deepseek-v4-pro'),
        );
    }

    public function test_it_refuses_a_provider_the_configuration_does_not_declare(): void
    {
        $this->assertRefusal(
            'unauthorised_model',
            fn () => $this->authorise('factory-primary', 'openai/gpt-5'),
        );
    }

    public function test_a_provider_the_mandatory_policies_do_not_allow_never_reaches_a_selection_at_all(): void
    {
        // Declared as a provider and then denied by the document's own
        // last-match-wins policy list. The selection checks this too — a
        // provider the policies deny is a provider nothing may select — but
        // the check is unreachable belt-and-braces, because the configuration
        // validator refuses such a document on the host before anything is
        // installed, let alone selected. That it is refused *earlier* is the
        // stronger result, so this asserts the earlier refusal.
        $document = $this->baselineConfiguration();
        $document['policies'] = array_values(array_filter(
            $document['policies'],
            fn (array $rule) => ! ($rule['action'] === 'provider.use' && $rule['resource'] === 'deepseek'),
        ));

        $this->approveConfiguration($document);

        $this->assertRefusal('unapproved_provider', fn () => $this->authorise('factory-primary'));
    }

    public function test_it_refuses_a_variant_the_model_does_not_declare(): void
    {
        $this->assertRefusal(
            'unauthorised_model_variant',
            fn () => $this->authorise('factory-primary', 'deepseek/deepseek-flash', 'extreme'),
        );
    }

    public function test_it_refuses_a_variant_on_a_model_that_declares_none(): void
    {
        $this->approveConfiguration($this->configurationWith('providers.deepseek.models.deepseek-flash.variants', []));

        $this->assertRefusal(
            'unauthorised_model_variant',
            fn () => $this->authorise('factory-primary', 'deepseek/deepseek-flash', 'high'),
        );
    }

    public function test_it_refuses_two_different_variants_rather_than_resolving_them(): void
    {
        $this->assertRefusal(
            'conflicting_model_variant',
            fn () => $this->authorise('factory-primary', 'deepseek/deepseek-flash#high', 'low'),
        );
    }

    public function test_it_refuses_a_model_reference_that_is_not_one(): void
    {
        $this->assertRefusal('unauthorised_model', fn () => $this->authorise('factory-primary', 'deepseek-flash'));
    }

    /*
    |--------------------------------------------------------------------------
    | Simulated and real providers
    |--------------------------------------------------------------------------
    */

    public function test_it_reports_whether_its_provider_is_a_simulated_one(): void
    {
        $selection = $this->authorise('factory-primary');

        $this->assertFalse($selection->simulated(['sim']));
        $this->assertTrue($selection->simulated(['sim', 'deepseek']));
        $this->assertFalse($selection->simulated([]));
    }

    public function test_it_reports_whether_its_provider_is_authorised_for_real_work(): void
    {
        $selection = $this->authorise('factory-primary');

        $this->assertTrue($selection->authorisedForRealWork(['deepseek']));
        $this->assertFalse($selection->authorisedForRealWork(['anthropic']));
        $this->assertFalse($selection->authorisedForRealWork([]));
    }

    public function test_it_never_carries_a_credential_an_endpoint_or_a_price(): void
    {
        $described = $this->authorise('factory-primary', 'deepseek/deepseek-flash#high')->describe();

        $this->assertSame([
            'agent', 'provider', 'model', 'variant', 'reference', 'model_source',
        ], array_keys($described));

        $flattened = (string) json_encode($described);

        $this->assertStringNotContainsString('api.deepseek.com', $flattened);
        $this->assertStringNotContainsString('apiKey', $flattened);
        $this->assertStringNotContainsString('FACTORY_ENGINEERING_', $flattened);
    }

    /*
    |--------------------------------------------------------------------------
    | Helpers
    |--------------------------------------------------------------------------
    */

    private function authorise(string $agent, ?string $model = null, ?string $variant = null): EngineeringSelection
    {
        return EngineeringSelection::authorise(
            app(OpenCodeConfiguration::class)->approved(),
            $agent,
            $model,
            $variant,
        );
    }

    private function assertRefusal(string $type, callable $operation): void
    {
        try {
            $operation();
        } catch (OpenCodeException $e) {
            $this->assertSame($type, $e->type, $e->getMessage());

            return;
        }

        $this->fail(sprintf('Expected a [%s] refusal and nothing was refused.', $type));
    }
}
