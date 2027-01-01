<?php

namespace Tests\Unit\OpenCode;

use App\OpenCode\NativeConfiguration;
use App\OpenCode\RecordedPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecordedPricingTest extends TestCase
{
    public function test_every_declared_model_is_recorded_and_nothing_but_its_numbers(): void
    {
        $recorded = RecordedPricing::declaredIn($this->configuration());

        $this->assertSame(['USD', 1_000_000], [$recorded['currency'], $recorded['per_tokens']]);
        $this->assertSame(
            ['cost' => [['input' => 1.0, 'output' => 2.0, 'cache' => ['read' => 0.1, 'write' => 1.25]]], 'supported' => true],
            $recorded['models']['sim']['primary'],
        );
        $this->assertSame(['primary', 'reasoner', 'titler'], array_keys($recorded['models']['sim']));
        $this->assertSame([
            'title' => ['provider' => 'sim', 'model' => 'titler', 'variant' => null], 'compaction' => null,
        ], $recorded['internal_models']);
        $this->assertStringNotContainsString('env:', (string) json_encode($recorded));
    }

    /** @param  array<int, array<string, mixed>>|string  $expected */
    #[DataProvider('prices')]
    public function test_a_price_is_what_was_declared_or_says_why_there_is_none(mixed $cost, array|string $expected): void
    {
        $recorded = RecordedPricing::declaredIn($this->configuration($cost));
        // As it is once the database has had it.
        $kept = RecordedPricing::of(['pricing' => json_decode((string) json_encode($recorded), true)]);

        $this->assertEquals($expected, $kept->ratesFor('sim', 'primary'));
    }

    /** @return array<string, array{0: mixed, 1: array<int, array<string, mixed>>|string}> */
    public static function prices(): array
    {
        $tier = ['input' => 2, 'output' => 4, 'tier' => ['type' => 'context', 'size' => 200000]];

        return [
            'explicitly free' => [['input' => 0, 'output' => 0], [['input' => 0, 'output' => 0]]],
            'not declared' => [null, 'pricing_not_declared'],
            'an empty list' => [[], 'pricing_not_declared'],
            'one that depends on the context' => [[['input' => 1, 'output' => 2], $tier], [['input' => 1, 'output' => 2], $tier]],
            'a rate the runtime has no notion of' => [['input' => 1, 'output' => 2, 'reasoning' => 9], 'pricing_not_supported'],
            'a condition it does not know' => [[['input' => 1, 'output' => 2, 'tier' => ['type' => 'hour', 'size' => 3]]], 'pricing_not_supported'],
            'half a price' => [['input' => 1], 'pricing_not_supported'],
            'a price below nothing' => [['input' => -1, 'output' => 2], 'pricing_not_supported'],
        ];
    }

    public function test_a_variant_with_a_price_of_its_own_is_not_charged_the_models(): void
    {
        $pricing = RecordedPricing::of(['pricing' => RecordedPricing::declaredIn($this->configuration(
            ['input' => 1, 'output' => 2], ['variants' => [['id' => 'fast', 'cost' => ['input' => 9, 'output' => 9]], ['id' => 'high']]],
        ))]);

        $this->assertSame('pricing_not_supported', $pricing->ratesFor('sim', 'primary', 'fast'));
        $this->assertSame([['input' => 1, 'output' => 2]], $pricing->ratesFor('sim', 'primary', 'high'));
        $this->assertSame('pricing_not_recorded', $pricing->ratesFor('sim', 'never-declared'));
    }

    /** @param  array<string, mixed>  $model */
    private function configuration(mixed $cost = ['input' => 1.0, 'output' => 2.0, 'cache' => ['read' => 0.1, 'write' => 1.25]], array $model = []): NativeConfiguration
    {
        $document = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/opencode/examples/simulated.example.json'), true);
        $document['providers']['sim']['models']['primary'] = $model + $document['providers']['sim']['models']['primary'];
        $document['providers']['sim']['models']['primary']['cost'] = $cost;

        return NativeConfiguration::validated($document, ['FACTORY_ENGINEERING_SIM_API_KEY' => 'FACTORY_ENGINEERING_SIM_API_KEY'], 'a test');
    }
}
