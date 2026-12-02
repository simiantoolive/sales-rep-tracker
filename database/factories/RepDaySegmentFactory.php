<?php

namespace Database\Factories;

use App\Enums\SegmentType;
use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepDaySegment>
 */
class RepDaySegmentFactory extends Factory
{
    /**
     * Define the model's default state: a stop segment.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startedAt = CarbonImmutable::now()->subHours(2);
        $endedAt = $startedAt->addMinutes(20);

        return [
            'rep_day_summary_id' => RepDaySummary::factory(),
            'sequence' => fake()->unique()->numberBetween(0, 100000),
            'type' => SegmentType::Stop,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'duration_seconds' => 1200,
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'distance_meters' => 0,
            'point_count' => 15,
            'path_polyline' => null,
        ];
    }

    /**
     * Indicate that the segment represents a stationary stop.
     */
    public function stop(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => SegmentType::Stop,
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'distance_meters' => 0,
            'path_polyline' => null,
        ]);
    }

    /**
     * Indicate that the segment represents movement between stops.
     */
    public function move(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => SegmentType::Move,
            'latitude' => null,
            'longitude' => null,
            'distance_meters' => fake()->randomFloat(2, 50, 2500),
            'path_polyline' => '_p~iF~ps|U_ulLnnqC',
        ]);
    }
}
