<?php

namespace App\Http\Resources;

use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Formats one representative's zone visit summary in a Zone Report.
 */
class ZoneVisitResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{
     *     user_id: int,
     *     name: string,
     *     email: string,
     *     total_seconds: int,
     *     visit_count: int,
     *     first_entered_at: string,
     *     last_exited_at: string,
     *     first_entered_at_local: string,
     *     last_exited_at_local: string
     * }
     */
    public function toArray(Request $request): array
    {
        $timezone = TrackingDay::businessTimezone();
        /** @var CarbonImmutable $firstEntered */
        $firstEntered = $this->resource['first_entered_at'];
        /** @var CarbonImmutable $lastExited */
        $lastExited = $this->resource['last_exited_at'];

        return [
            'user_id' => $this->resource['user_id'],
            'name' => $this->resource['name'],
            'email' => $this->resource['email'],
            'total_seconds' => $this->resource['total_seconds'],
            'visit_count' => $this->resource['visit_count'],
            'first_entered_at' => $firstEntered->utc()->toIso8601ZuluString(),
            'last_exited_at' => $lastExited->utc()->toIso8601ZuluString(),
            'first_entered_at_local' => $firstEntered->setTimezone($timezone)->toIso8601String(),
            'last_exited_at_local' => $lastExited->setTimezone($timezone)->toIso8601String(),
        ];
    }
}
