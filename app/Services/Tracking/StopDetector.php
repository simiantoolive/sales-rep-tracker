<?php

namespace App\Services\Tracking;

use App\Support\Geo\GeoMath;
use Carbon\CarbonImmutable;

/**
 * Detects stationary stops from chronologically ordered GPS readings.
 *
 * A stop is emitted only when:
 * 1. Every reading in the window lies within `radiusMeters` of the window's
 *    centroid (preventing a drifting centroid from misclassifying slow movement).
 * 2. No consecutive gap inside the window exceeds `maxGapSeconds` (preventing
 *    telemetry blackouts from being treated as stationary stops).
 * 3. Total elapsed time from the first to last reading in the window is at
 *    least `minDurationSeconds`.
 */
class StopDetector
{
    /**
     * Find non-overlapping qualifying stops in an ordered list of GPS points.
     *
     * @param  list<array{lat: float, lng: float, recorded_at: CarbonImmutable}>  $points
     * @return list<array{start_index: int, end_index: int, latitude: float, longitude: float}>
     */
    public function detect(
        array $points,
        ?float $radiusMeters = null,
        ?int $minDurationSeconds = null,
        ?int $maxGapSeconds = null,
    ): array {
        $radius = $radiusMeters ?? (float) config('tracking.stops.radius_meters', 50.0);
        $minDuration = $minDurationSeconds ?? (int) config('tracking.stops.min_duration_seconds', 900);
        $maxGap = $maxGapSeconds ?? (int) config('tracking.stops.max_gap_seconds', 300);

        $count = count($points);
        if ($count < 2) {
            return [];
        }

        $stops = [];
        $i = 0;

        while ($i < $count - 1) {
            $sumLat = $points[$i]['lat'];
            $sumLng = $points[$i]['lng'];
            $bestEnd = $i;
            $bestLat = $sumLat;
            $bestLng = $sumLng;

            for ($candidate = $i + 1; $candidate < $count; $candidate++) {
                $gap = $points[$candidate]['recorded_at']->getTimestamp()
                    - $points[$candidate - 1]['recorded_at']->getTimestamp();

                if ($gap > $maxGap) {
                    break;
                }

                $sumLat += $points[$candidate]['lat'];
                $sumLng += $points[$candidate]['lng'];
                $windowSize = $candidate - $i + 1;
                $candLat = $sumLat / $windowSize;
                $candLng = $sumLng / $windowSize;

                if (! $this->allPointsWithinRadius($points, $i, $candidate, $candLat, $candLng, $radius)) {
                    break;
                }

                $bestEnd = $candidate;
                $bestLat = $candLat;
                $bestLng = $candLng;
            }

            $duration = $points[$bestEnd]['recorded_at']->getTimestamp()
                - $points[$i]['recorded_at']->getTimestamp();

            if ($bestEnd > $i && $duration >= $minDuration) {
                $stops[] = [
                    'start_index' => $i,
                    'end_index' => $bestEnd,
                    'latitude' => round($bestLat, 6),
                    'longitude' => round($bestLng, 6),
                ];

                $i = $bestEnd + 1;

                continue;
            }

            $i++;
        }

        return $stops;
    }

    /**
     * Verify that every point in `$points[$start..$end]` is within `$radiusMeters`
     * of the candidate centroid `($centerLat, $centerLng)`.
     *
     * @param  list<array{lat: float, lng: float, recorded_at: CarbonImmutable}>  $points
     */
    private function allPointsWithinRadius(
        array $points,
        int $start,
        int $end,
        float $centerLat,
        float $centerLng,
        float $radiusMeters,
    ): bool {
        // Check newest point first (most likely to fail when exiting a stop).
        for ($k = $end; $k >= $start; $k--) {
            $distance = GeoMath::haversineMeters(
                $points[$k]['lat'],
                $points[$k]['lng'],
                $centerLat,
                $centerLng,
            );

            if ($distance > $radiusMeters) {
                return false;
            }
        }

        return true;
    }
}
