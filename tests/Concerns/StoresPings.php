<?php

namespace Tests\Concerns;

use App\Models\LocationPing;
use App\Models\SalesRep;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;

/**
 * Persists synthetic tracks as raw location pings.
 */
trait StoresPings
{
    use BuildsTracks;

    /**
     * Unix timestamp for a local time on a business day.
     */
    protected function localTimestamp(string $date, int $hour, int $minute = 0): int
    {
        return TrackingDay::parse($date)->setTime($hour, $minute)->getTimestamp();
    }

    /**
     * @param  list<array{lat: float, lng: float, at: int}>  $points
     */
    protected function storePings(SalesRep $salesRep, array $points, float $accuracyMeters = 8): void
    {
        LocationPing::query()->insert(array_map(fn (array $point): array => [
            'sales_rep_id' => $salesRep->id,
            'recorded_at' => CarbonImmutable::createFromTimestamp($point['at'], 'UTC')->format(TrackingDay::STORAGE_FORMAT),
            'latitude' => round($point['lat'], 6),
            'longitude' => round($point['lng'], 6),
            'accuracy_meters' => $accuracyMeters,
            'speed_mps' => 0,
        ], $points));
    }
}
