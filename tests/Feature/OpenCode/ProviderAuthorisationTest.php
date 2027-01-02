<?php

namespace Tests\Feature\OpenCode;

use App\OpenCode\EngineeringInvocation;
use App\OpenCode\OpenCodeException;
use App\OpenCode\ProviderAuthorisation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PreparesOpenCodeFixtures;
use Tests\TestCase;

/**
 * Which providers an invocation could use, and whether all of them may be.
 *
 * Every document starts from the shipped one, whose agents all run on deepseek.
 */
class ProviderAuthorisationTest extends TestCase
{
    use PreparesOpenCodeFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('factory.opencode.invocation.simulated_providers', ['sim']);
    }

    protected function tearDown(): void
    {
        $this->discardOpenCodeFixtures();

        parent::tearDown();
    }

    public function test_configuring_a_provider_does_not_authorise_it_and_naming_it_does(): void
    {
        $this->assertRefusedFor(['deepseek'], $this->baselineConfiguration());

        $this->authorise('deepseek');
        $this->assertSame(['deepseek'], $this->require());
    }

    public function test_simulated_providers_need_no_authorisation(): void
    {
        config()->set('factory.opencode.invocation.simulated_providers', ['deepseek']);
        $this->approveConfiguration();

        $this->assertSame([], $this->require());
        app(ProviderAuthorisation::class)->requireSimulated(app(EngineeringInvocation::class)->authorise('factory-primary'));
    }

    /** @param  array<string, string>  $models  Dotted keys, and the provider whose model goes there. */
    #[DataProvider('waysToReachAnotherProvider')]
    public function test_the_primary_providers_authorisation_does_not_extend_to_others(array $models): void
    {
        $this->authorise('deepseek');
        $document = $this->withProvider('openrouter');

        foreach ($models as $key) {
            data_set($document, $key, 'openrouter/model');
        }

        $this->assertRefusedFor(['openrouter'], $document);

        $this->authorise('deepseek', 'openrouter');
        $this->assertEqualsCanonicalizing(['deepseek', 'openrouter'], $this->require());
    }

    public static function waysToReachAnotherProvider(): array
    {
        return [
            'a subagent' => [['agent.factory-reviewer.model']],
            'the default model' => [['model']],
            'the small model' => [['small_model']],
        ];
    }

    public function test_a_simulated_primary_does_not_hide_a_real_subagent(): void
    {
        config()->set('factory.opencode.invocation.simulated_providers', ['deepseek']);
        $document = $this->withProvider('openrouter');
        $document['agent']['factory-reviewer']['model'] = 'openrouter/model';

        $this->assertRefusedFor(['openrouter'], $document);

        $this->expectExceptionMessage('openrouter');
        app(ProviderAuthorisation::class)->requireSimulated(app(EngineeringInvocation::class)->authorise('factory-primary'));
    }

    public function test_a_model_chosen_in_place_of_the_agents_own_is_held_to_it_as_well(): void
    {
        $this->authorise('deepseek');
        $this->approveConfiguration($this->withProvider('openrouter'));

        $this->assertSame(['openrouter'], $this->refusedFor('openrouter/model'));
    }

    public function test_a_provider_nothing_names_is_left_out_only_while_its_key_is_withheld(): void
    {
        $this->authorise('deepseek');

        $this->approveConfiguration($this->withProvider('openrouter'));
        $this->assertSame(['deepseek'], $this->require());

        // The key it shares is delivered for deepseek, so nothing stops it.
        $this->assertRefusedFor(['openrouter'], $this->withProvider('openrouter', 'FACTORY_ENGINEERING_DEEPSEEK_API_KEY'));
    }

    public function test_a_provider_the_policies_allow_without_declaring_it_counts(): void
    {
        $this->authorise('deepseek');
        $document = $this->baselineConfiguration();
        $document['policies'][] = ['action' => 'provider.use', 'resource' => 'undeclared', 'effect' => 'allow'];

        $this->assertRefusedFor(['undeclared'], $document);
    }

    private function authorise(string ...$providers): void
    {
        config()->set('factory.opencode.invocation.authorised_providers', $providers);
    }

    /** @return array<int, string> */
    private function require(?string $model = null): array
    {
        return app(ProviderAuthorisation::class)->require(app(EngineeringInvocation::class)->authorise('factory-primary', $model));
    }

    /** @param  array<int, string>  $providers */
    private function assertRefusedFor(array $providers, array $document): void
    {
        $this->approveConfiguration($document);

        $this->assertSame($providers, $this->refusedFor());
    }

    /** @return array<int, string> The providers the refusal names. */
    private function refusedFor(?string $model = null): array
    {
        try {
            $this->require($model);
        } catch (OpenCodeException $exception) {
            $this->assertSame('engineering_provider_not_authorised', $exception->type);
            preg_match('/could use (.+?), which is not authorised/', $exception->getMessage(), $matches);

            return preg_split('/\W+/', $matches[1] ?? '', flags: PREG_SPLIT_NO_EMPTY);
        }

        $this->fail('The invocation was not refused.');
    }

    private function withProvider(string $name, string $key = 'FACTORY_ENGINEERING_OPENROUTER_API_KEY'): array
    {
        $document = $this->baselineConfiguration();
        $document['providers'][$name] = ['name' => $name, 'env' => [$key], 'settings' => ['apiKey' => '{env:'.$key.'}']]
            + $document['providers']['deepseek'];
        $document['providers'][$name]['models'] = ['model' => $document['providers']['deepseek']['models']['deepseek-flash']];
        $document['policies'][] = ['action' => 'provider.use', 'resource' => $name, 'effect' => 'allow'];

        return $document;
    }
}
