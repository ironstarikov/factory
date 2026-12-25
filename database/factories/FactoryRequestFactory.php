<?php

namespace Database\Factories;

use App\Enums\FactoryRequestStatus;
use App\Intake\IntakePayload;
use App\Models\FactoryRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FactoryRequest>
 */
class FactoryRequestFactory extends Factory
{
    protected $model = FactoryRequest::class;

    public function definition(): array
    {
        $payload = [
            'request' => $this->faker->sentence(),
            'context' => ['repository' => $this->faker->slug()],
        ];

        return [
            'external_id' => null,
            'payload' => $payload,
            'payload_hash' => IntakePayload::hashOf($payload),
            'status' => FactoryRequestStatus::Received,
            'strategy' => null,
            'qualification_result' => null,
        ];
    }
}
