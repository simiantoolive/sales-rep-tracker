<?php

namespace App\Services\Tracking;

use App\Models\LocationPing;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Config;

/**
 * Reads raw pings as lightweight arrays (no model hydration) for analysis.
 */
final class TrackLoader
{
    public function __construct(
        #[Config('tracking.max_accuracy_meters')] private float $maxAccuracyMeters,
    ) {}

    /**
     * Usable pings for a rep on a business day, oldest first.
     *
     * @return list<array{lat: float, lng: float, at: int}>
     */
    public function forRepOnDay(int $salesRepId, CarbonImmutable $day): array
    {
        [$rangeStart, $rangeEnd] = TrackingDay::shiftUtcRange($day);

        return LocationPing::query()
            ->toBase()
            ->where('sales_rep_id', $salesRepId)
            ->where('recorded_at', '>=', $rangeStart)
            ->where('recorded_at', '<', $rangeEnd)
            ->where(function ($query): void {
                $query->whereNull('accuracy_meters')
                    ->orWhere('accuracy_meters', '<=', $this->maxAccuracyMeters);
            })
            ->orderBy('recorded_at')
            ->get(['latitude', 'longitude', 'recorded_at'])
            ->map(fn (object $row): array => [
                'lat' => (float) $row->latitude,
                'lng' => (float) $row->longitude,
                'at' => CarbonImmutable::parse($row->recorded_at, 'UTC')->getTimestamp(),
            ])
            ->all();
    }

    /**
     * IDs of reps that have at least one ping on the business day.
     *
     * @return list<int>
     */
    public function repIdsActiveOn(CarbonImmutable $day): array
    {
        [$rangeStart, $rangeEnd] = TrackingDay::shiftUtcRange($day);

        return LocationPing::query()
            ->where('recorded_at', '>=', $rangeStart)
            ->where('recorded_at', '<', $rangeEnd)
            ->distinct()
            ->orderBy('sales_rep_id')
            ->pluck('sales_rep_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
