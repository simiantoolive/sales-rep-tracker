<?php

namespace Database\Factories;

use App\Models\RepDayRevision;
use App\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepDayRevision>
 */
class RepDayRevisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * The user is always derived from the shift, so `->for($shift)` produces a
     * revision counter owned by the shift's rep.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'shift_id' => Shift::factory(),
            'user_id' => fn (array $attributes): int => Shift::query()->findOrFail($attributes['shift_id'])->user_id,
            'tracked_on' => CarbonImmutable::today()->toDateString(),
            'revision' => 0,
        ];
    }
}
