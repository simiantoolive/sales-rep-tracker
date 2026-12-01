<?php

namespace App\Http\Resources;

use App\Support\TrackingDay;
use Carbon\CarbonInterval;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read array{started_at: int, ended_at: int, duration_seconds: int, lat: float, lng: float, point_count: int} $resource
 */
class StopResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'latitude' => $this->resource['lat'],
            'longitude' => $this->resource['lng'],
            'arrived_at' => TrackingDay::localTime($this->resource['started_at'])->toIso8601String(),
            'departed_at' => TrackingDay::localTime($this->resource['ended_at'])->toIso8601String(),
            'duration_seconds' => $this->resource['duration_seconds'],
            'duration_human' => CarbonInterval::seconds($this->resource['duration_seconds'])->cascade()->forHumans(['short' => true]),
            'ping_count' => $this->resource['point_count'],
        ];
    }
}
