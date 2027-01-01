<?php

namespace Tests\Evaluation;

use App\Enums\QualificationStrategy;
use App\Models\FactoryRequest;
use App\Qualification\QualificationDecision;
use App\Qualification\RequestQualificationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Live evaluation of the configured model against representative examples.
 *
 * This is not an application test: it calls a real AI provider and costs
 * money, so it skips itself unless FACTORY_LIVE_AI_EVALUATION is enabled and
 * the configured provider has credentials. Run it deliberately:
 *
 *   FACTORY_LIVE_AI_EVALUATION=true php artisan test --testsuite=Evaluation
 *
 * A failure here says the model classified an example differently, not that
 * the application is broken. Treat it as a signal about the model and the
 * instructions, and keep the example set small.
 */
class QualificationModelEvaluationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('FACTORY_LIVE_AI_EVALUATION', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->markTestSkipped('Live AI evaluation is disabled. Set FACTORY_LIVE_AI_EVALUATION=true to run it.');
        }

        $provider = config('factory.qualification.provider');

        if (blank(config('ai.providers.'.$provider.'.key'))) {
            $this->markTestSkipped(sprintf('No API key is configured for AI provider [%s].', $provider));
        }
    }

    protected function callsRealProviders(): bool
    {
        return true;
    }

    /** @param array<string, mixed> $context */
    #[DataProvider('examples')]
    public function test_the_model_reaches_the_expected_decision(
        string $request,
        array $context,
        bool $accepted,
        ?QualificationStrategy $strategy,
    ): void {
        $factoryRequest = FactoryRequest::factory()->create([
            'payload' => array_filter(['request' => $request, 'context' => $context ?: null]),
        ]);

        $decision = QualificationDecision::fromStructuredResponse(
            (new RequestQualificationAgent)
                ->prompt(RequestQualificationAgent::promptFor($factoryRequest))
                ->structured,
        );

        $this->assertSame($accepted, $decision->accepted, 'Reason given: '.$decision->reason);
        $this->assertSame($strategy, $decision->strategy, 'Reason given: '.$decision->reason);
    }

    public static function examples(): array
    {
        $examples = require __DIR__.'/qualification_examples.php';

        return collect($examples)
            ->mapWithKeys(fn (array $example): array => [$example['request'] => array_values($example)])
            ->all();
    }
}
