<?php

namespace Database\Factories;

use App\Models\LocationPing;
use App\Models\SalesRep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationPing>
 */
class LocationPingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sales_rep_id' => SalesRep::factory(),
            'recorded_at' => now()->subMinutes(fake()->numberBetween(1, 600))->startOfSecond(),
            'latitude' => fake()->latitude(6.85, 6.95),
            'longitude' => fake()->longitude(79.83, 79.90),
            'accuracy_meters' => fake()->randomFloat(1, 3, 25),
            'speed_mps' => fake()->randomFloat(2, 0, 2),
        ];
    }

    /**
     * A ping with an unusable GPS fix.
     */
    public function inaccurate(): static
    {
        return $this->state(fn (): array => ['accuracy_meters' => 500.0]);
    }
}
