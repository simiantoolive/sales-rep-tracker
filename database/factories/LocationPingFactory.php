<?php

namespace Database\Factories;

use App\Models\LocationPing;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationPing>
 */
class LocationPingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The user is always derived from the shift, so `->for($shift)` produces a
     * ping owned by the shift's rep.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shift_id' => Shift::factory()->active(),
            'user_id' => fn (array $attributes): int => Shift::query()->findOrFail($attributes['shift_id'])->user_id,
            'reading_id' => fake()->uuid(),
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'recorded_at' => CarbonImmutable::now()->subMinutes(fake()->numberBetween(1, 30)),
            'received_at' => fn (array $attributes): CarbonImmutable => CarbonImmutable::parse($attributes['recorded_at'])->addSeconds(fake()->numberBetween(1, 60)),
            'accuracy_meters' => fake()->randomFloat(1, 3, 50),
            'speed_mps' => fake()->randomFloat(2, 0, 5),
        ];
    }

    /**
     * Indicate that the phone did not report an accuracy.
     */
    public function withoutAccuracy(): static
    {
        return $this->state(fn (array $attributes) => [
            'accuracy_meters' => null,
        ]);
    }

    /**
     * Indicate that the phone did not report a speed.
     */
    public function withoutSpeed(): static
    {
        return $this->state(fn (array $attributes) => [
            'speed_mps' => null,
        ]);
    }
}
