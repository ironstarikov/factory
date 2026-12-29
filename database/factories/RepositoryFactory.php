<?php

namespace Database\Factories;

use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Repository>
 */
class RepositoryFactory extends Factory
{
    protected $model = Repository::class;

    public function definition(): array
    {
        $name = $this->faker->userName().'/'.$this->faker->slug(2);

        return [
            'github_id' => $this->faker->unique()->numberBetween(1, 999_999_999),
            'name' => $name,
            'clone_url' => 'https://github.com/'.$name.'.git',
            'default_branch' => 'main',
            'access_token' => 'github_pat_'.$this->faker->regexify('[A-Za-z0-9_]{40}'),
            'enabled' => false,
        ];
    }

    public function enabled(): static
    {
        return $this->state(fn () => ['enabled' => true]);
    }

    public function withoutCredentials(): static
    {
        return $this->state(fn () => ['access_token' => null]);
    }
}
