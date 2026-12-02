<?php

namespace App\Http\Resources;

use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formats one qualifying stop in a Stop Report.
 */
class StopResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     shift_id: int,
     *     latitude: float,
     *     longitude: float,
     *     arrived_at: string,
     *     departed_at: string,
     *     arrived_at_local: string,
     *     departed_at_local: string,
     *     duration_seconds: int,
     *     point_count: int
     * }
     */
    public function toArray(Request $request): array
    {
        $timezone = TrackingDay::businessTimezone();
        /** @var CarbonImmutable $arrivedAt */
        $arrivedAt = $this->resource['arrived_at'];
        /** @var CarbonImmutable $departedAt */
        $departedAt = $this->resource['departed_at'];

        return [
            'shift_id' => $this->resource['shift_id'],
            'latitude' => round((float) $this->resource['latitude'], 6),
            'longitude' => round((float) $this->resource['longitude'], 6),
            'arrived_at' => $arrivedAt->utc()->toIso8601ZuluString(),
            'departed_at' => $departedAt->utc()->toIso8601ZuluString(),
            'arrived_at_local' => $arrivedAt->setTimezone($timezone)->toIso8601String(),
            'departed_at_local' => $departedAt->setTimezone($timezone)->toIso8601String(),
            'duration_seconds' => $this->resource['duration_seconds'],
            'point_count' => $this->resource['point_count'],
        ];
    }
}
