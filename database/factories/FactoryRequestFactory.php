<?php

namespace Database\Factories;

use App\Enums\FactoryRequestStatus;
use App\Intake\IntakePayload;
use App\Models\FactoryRequest;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FactoryRequest>
 */
class FactoryRequestFactory extends Factory
{
    protected $model = FactoryRequest::class;

    /**
     * A request as intake records one: targeted at a repository the Factory may
     * actually work on, and carrying the submitted target in its payload.
     *
     * The repository is enabled and verified because that is what admission
     * requires; a fixture that was not would only ever test the refusal. The
     * effective reference is the default branch {@see RepositoryFactory} gives
     * every registration, which is what intake would have settled on for a
     * submission that omitted `ref`.
     */
    public function definition(): array
    {
        return [
            'external_id' => null,
            'repository_id' => Repository::factory()->enabled()->verified(),
            'target_ref' => 'main',
            'payload' => fn (array $attributes): array => [
                'repository_id' => $attributes['repository_id'],
                'request' => $this->faker->sentence(),
                'context' => ['description' => $this->faker->sentence()],
            ],
            'payload_hash' => fn (array $attributes): string => IntakePayload::hashOf($attributes['payload']),
            'status' => FactoryRequestStatus::Received,
            'strategy' => null,
            'qualification_result' => null,
        ];
    }

    /**
     * A request as it was recorded before repository targeting became
     * mandatory: no association, no effective reference, and a payload with no
     * target in it.
     *
     * These exist in installations that ran earlier milestones. They are
     * preserved and readable, and they are not executable.
     */
    public function untargeted(): static
    {
        return $this->state(function (): array {
            $payload = [
                'request' => $this->faker->sentence(),
                'context' => ['description' => $this->faker->sentence()],
            ];

            return [
                'repository_id' => null,
                'target_ref' => null,
                'payload' => $payload,
                'payload_hash' => IntakePayload::hashOf($payload),
            ];
        });
    }
}
