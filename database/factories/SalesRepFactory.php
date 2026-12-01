<?php

namespace Database\Factories;

use App\Models\SalesRep;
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
            'device_id' => fake()->unique()->uuid(),
        ];
    }
}
