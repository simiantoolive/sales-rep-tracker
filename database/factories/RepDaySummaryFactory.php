<?php

namespace Database\Factories;

use App\Models\RepDaySummary;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepDaySummary>
 */
class RepDaySummaryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The user is always derived from the shift, so `->for($shift)` produces a
     * summary owned by the shift's rep.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shift_id' => Shift::factory(),
            'user_id' => fn (array $attributes): int => Shift::query()->findOrFail($attributes['shift_id'])->user_id,
            'tracked_on' => CarbonImmutable::today()->toDateString(),
            'ping_count' => 0,
            'distance_meters' => 0,
            'first_ping_at' => null,
            'last_ping_at' => null,
            'track_polyline' => null,
            'is_stale' => true,
            'source_revision' => 0,
            'processed_at' => null,
        ];
    }

    /**
     * Indicate that the summary has been processed up to the given revision.
     */
    public function processed(int $revision = 1): static
    {
        return $this->state(function (array $attributes) use ($revision): array {
            $firstPing = CarbonImmutable::now()->subHours(4);

            return [
                'ping_count' => 120,
                'distance_meters' => 4250.5,
                'first_ping_at' => $firstPing,
                'last_ping_at' => $firstPing->addHours(3),
                'track_polyline' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@',
                'is_stale' => false,
                'source_revision' => $revision,
                'processed_at' => CarbonImmutable::now(),
            ];
        });
    }
}
