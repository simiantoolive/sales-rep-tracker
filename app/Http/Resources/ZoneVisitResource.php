<?php

namespace App\Http\Resources;

use App\Models\SalesRep;
use App\Support\TrackingDay;
use Carbon\CarbonInterval;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read array{sales_rep: SalesRep, first_entered_at: int, last_seen_inside_at: int, entries: int, pings_inside: int, estimated_seconds_inside: int} $resource
 */
class ZoneVisitResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $salesRep = $this->resource['sales_rep'];

        return [
            'sales_rep' => [
                'id' => $salesRep->id,
                'name' => $salesRep->name,
                'employee_code' => $salesRep->employee_code,
            ],
            'first_entered_at' => TrackingDay::localTime($this->resource['first_entered_at'])->toIso8601String(),
            'last_seen_inside_at' => TrackingDay::localTime($this->resource['last_seen_inside_at'])->toIso8601String(),
            'entries' => $this->resource['entries'],
            'pings_inside' => $this->resource['pings_inside'],
            'estimated_seconds_inside' => $this->resource['estimated_seconds_inside'],
            'estimated_time_inside_human' => CarbonInterval::seconds($this->resource['estimated_seconds_inside'])->cascade()->forHumans(['short' => true]),
        ];
    }
}
