<?php

namespace Database\Factories;

use App\Models\Shift;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    /**
     * Define the model's default state: a finished shift.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'started_at' => now()->subHours(8),
            'ended_at' => now()->subHour(),
        ];
    }

    /**
     * Indicate that the shift has not ended yet.
     */
    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'started_at' => now()->subHour(),
            'ended_at' => null,
        ]);
    }
}
