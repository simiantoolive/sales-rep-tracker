<?php

namespace Database\Factories;

use App\Models\SalesRep;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesRep>
 */
class SalesRepFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'employee_code' => fake()->unique()->bothify('REP-####'),
            'manager_id' => null,
        ];
    }

    /**
     * Assign the rep to a manager's team.
     */
    public function managedBy(User $manager): static
    {
        return $this->state(fn (array $attributes): array => ['manager_id' => $manager->id]);
    }
}
