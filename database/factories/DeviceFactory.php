<?php

namespace Database\Factories;

use App\Models\Device;
use App\Models\SalesRep;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Device>
 */
class DeviceFactory extends Factory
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
            'identifier' => fake()->unique()->uuid(),
            'name' => fake()->randomElement(['Galaxy A15', 'Pixel 8a', 'Redmi Note 13']),
        ];
    }
}
