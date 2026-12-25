<?php

namespace Tests\Unit\Qualification;

use App\Enums\QualificationStrategy;
use App\Qualification\InvalidQualificationResponseException;
use App\Qualification\QualificationDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The AI response is advisory; these rules are what make it a decision.
 */
class QualificationDecisionTest extends TestCase
{
    public function test_it_accepts_a_valid_acceptance(): void
    {
        $decision = QualificationDecision::fromStructuredResponse([
            'accepted' => true,
            'strategy' => 'FixBug',
            'reason' => 'A specific defect is identified.',
        ]);

        $this->assertTrue($decision->accepted);
        $this->assertSame(QualificationStrategy::FixBug, $decision->strategy);
        $this->assertSame('A specific defect is identified.', $decision->reason);
    }

    public function test_it_accepts_a_valid_denial(): void
    {
        $decision = QualificationDecision::fromStructuredResponse([
            'accepted' => false,
            'strategy' => null,
            'reason' => 'The request contains several independent objectives.',
        ]);

        $this->assertFalse($decision->accepted);
        $this->assertNull($decision->strategy);
        $this->assertSame(
            'The request contains several independent objectives.',
            $decision->reason,
        );
    }

    public function test_it_ignores_fields_the_contract_does_not_define(): void
    {
        $decision = QualificationDecision::fromStructuredResponse([
            'accepted' => true,
            'strategy' => 'RunTests',
            'reason' => 'An existing suite is identified.',
            'plan' => ['step one'],
        ]);

        $this->assertSame(QualificationStrategy::RunTests, $decision->strategy);
        $this->assertSame(
            ['accepted' => true, 'strategy' => 'RunTests', 'reason' => 'An existing suite is identified.'],
            $decision->toArray(),
        );
    }

    /**
     * Null is the contract's way of saying "no strategy"; an empty string is
     * not a second way of saying it, and reading it as one would let a
     * half-filled response pass as a deliberate denial.
     */
    public function test_an_empty_strategy_string_is_an_unusable_response(): void
    {
        $this->expectException(InvalidQualificationResponseException::class);
        $this->expectExceptionMessageMatches('/the \[strategy\] field is an empty string/');

        QualificationDecision::fromStructuredResponse([
            'accepted' => false,
            'strategy' => '',
            'reason' => 'No supported strategy applies.',
        ]);
    }

    public function test_a_denial_still_requires_a_null_strategy(): void
    {
        $decision = QualificationDecision::fromStructuredResponse([
            'accepted' => false,
            'strategy' => null,
            'reason' => 'No supported strategy applies.',
        ]);

        $this->assertNull($decision->strategy);
        $this->assertFalse($decision->accepted);
    }

    /**
     * Undefined fields stay ignored, including alongside a denial: a response
     * is judged on the three fields the contract defines, not on its shape.
     */
    public function test_it_ignores_undefined_fields_on_a_denial_too(): void
    {
        $decision = QualificationDecision::fromStructuredResponse([
            'accepted' => false,
            'strategy' => null,
            'reason' => 'The request names no supported objective.',
            'confidence' => 0.42,
            'suggested_strategies' => ['FixBug', 'RunTests'],
        ]);

        $this->assertNull($decision->strategy);
        $this->assertSame([
            'accepted' => false,
            'strategy' => null,
            'reason' => 'The request names no supported objective.',
        ], $decision->toArray());
    }

    public function test_it_trims_and_bounds_the_reason(): void
    {
        $decision = QualificationDecision::fromStructuredResponse([
            'accepted' => false,
            'strategy' => null,
            'reason' => '  '.str_repeat('x', QualificationDecision::MAX_REASON_LENGTH + 100).'  ',
        ]);

        $this->assertSame(QualificationDecision::MAX_REASON_LENGTH, mb_strlen($decision->reason));
    }

    /** @param array<string, mixed> $response */
    #[DataProvider('invalidResponses')]
    public function test_it_rejects_an_unusable_response(array $response, string $expectedProblem): void
    {
        $this->expectException(InvalidQualificationResponseException::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($expectedProblem, '/').'/');

        QualificationDecision::fromStructuredResponse($response);
    }

    public static function invalidResponses(): array
    {
        $valid = ['accepted' => true, 'strategy' => 'FixBug', 'reason' => 'Fine.'];

        return [
            'missing accepted' => [
                ['strategy' => 'FixBug', 'reason' => 'Fine.'],
                'the [accepted] field is missing',
            ],
            'missing strategy' => [
                ['accepted' => true, 'reason' => 'Fine.'],
                'the [strategy] field is missing',
            ],
            'missing reason' => [
                ['accepted' => true, 'strategy' => 'FixBug'],
                'the [reason] field is missing',
            ],
            'empty response' => [
                [],
                'the [accepted] field is missing',
            ],
            'accepted is not a boolean' => [
                [...$valid, 'accepted' => 'yes'],
                'the [accepted] field is not a boolean',
            ],
            'empty strategy string' => [
                [...$valid, 'strategy' => ''],
                'the [strategy] field is an empty string',
            ],
            'blank reason' => [
                [...$valid, 'reason' => '   '],
                'the [reason] field is empty',
            ],
            'non string reason' => [
                [...$valid, 'reason' => ['Fine.']],
                'the [reason] field is empty',
            ],
            'unknown strategy' => [
                [...$valid, 'strategy' => 'DecomposeRequirement'],
                'the strategy [DecomposeRequirement] is not supported',
            ],
            'strategy of the wrong type' => [
                [...$valid, 'strategy' => ['FixBug']],
                'the [strategy] field is not a strategy identifier',
            ],
            'accepted without a strategy' => [
                [...$valid, 'strategy' => null],
                'the request was accepted without a strategy',
            ],
            'denied with a strategy' => [
                [...$valid, 'accepted' => false],
                'the request was denied but carried the strategy [FixBug]',
            ],
        ];
    }
}
