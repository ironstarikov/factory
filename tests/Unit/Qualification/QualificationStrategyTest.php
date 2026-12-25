<?php

namespace Tests\Unit\Qualification;

use App\Enums\QualificationStrategy;
use Tests\TestCase;

/**
 * The enumeration is the only strategy catalogue; nothing may duplicate it.
 */
class QualificationStrategyTest extends TestCase
{
    public function test_every_strategy_describes_its_purpose_and_outcome(): void
    {
        foreach (QualificationStrategy::cases() as $strategy) {
            $description = $strategy->description();

            $this->assertNotEmpty($description, $strategy->value);
            $this->assertStringContainsString('Expected outcome:', $description, $strategy->value);
        }
    }

    public function test_the_catalogue_supplied_to_the_agent_lists_every_strategy(): void
    {
        $catalogue = QualificationStrategy::catalogue();

        $this->assertCount(8, QualificationStrategy::cases());

        foreach (QualificationStrategy::cases() as $strategy) {
            $this->assertStringContainsString($strategy->value.': ', $catalogue);
            $this->assertStringContainsString($strategy->description(), $catalogue);
        }
    }

    public function test_requirement_decomposition_is_not_a_strategy(): void
    {
        $this->assertNull(QualificationStrategy::tryFrom('DecomposeRequirement'));
    }
}
