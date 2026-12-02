<?php

namespace App\Services\Tracking;

use App\Enums\SegmentType;
use App\Support\Geo\GeoMath;
use App\Support\Geo\Polyline;
use App\Support\Geo\TrackSimplifier;
use Carbon\CarbonImmutable;

/**
 * Transforms an ordered sequence of GPS readings for a single shift-day into
 * summary statistics, a simplified full-track polyline, and contiguous ordered
 * stop/move segments with no missing time or distance intervals between
 * adjacent segments.
 */
class ShiftDayAnalyzer
{
    public function __construct(
        private readonly StopDetector $stopDetector,
    ) {}

    /**
     * Analyse chronologically ordered GPS readings.
     *
     * Adjacent segments share their boundary timestamps: a movement segment
     * preceding a stop extends to the stop's first reading, and a movement
     * segment following a stop starts at the stop's last reading. Each segment's
     * `point_count` records its exclusive readings so `sum(point_count) === pingCount`
     * while `sum(duration_seconds) === last_ping_at - first_ping_at` and no
     * transition distance is dropped.
     *
     * @param  list<array{lat: float, lng: float, recorded_at: CarbonImmutable}>  $points
     */
    public function analyze(array $points): ShiftDayAnalysis
    {
        $count = count($points);

        if ($count === 0) {
            return new ShiftDayAnalysis(
                pingCount: 0,
                distanceMeters: 0.0,
                firstPingAt: null,
                lastPingAt: null,
                trackPolyline: null,
                segments: [],
            );
        }

        $tolerance = (float) config('tracking.track.simplify_tolerance_meters', 10.0);
        $stops = $this->stopDetector->detect($points);

        $segments = [];
        $sequence = 0;
        $cursor = 0;
        $prevStopEndIndex = null;
        $totalDistance = 0.0;

        foreach ($stops as $stop) {
            $stopStart = $stop['start_index'];
            $stopEnd = $stop['end_index'];

            // Emit a movement segment covering any exclusive points before this stop
            // OR the single transition interval between two immediately adjacent stops.
            if ($cursor < $stopStart || $prevStopEndIndex !== null) {
                $pathStart = $prevStopEndIndex ?? $cursor;
                $pathEnd = $stopStart;
                $exclusiveCount = $stopStart - $cursor;

                $moveSegment = $this->buildMoveSegment(
                    $sequence++,
                    array_slice($points, $pathStart, $pathEnd - $pathStart + 1),
                    $exclusiveCount,
                    $tolerance,
                );
                $totalDistance += $moveSegment['distance_meters'];
                $segments[] = $moveSegment;
            }

            $stopPoints = array_slice($points, $stopStart, $stopEnd - $stopStart + 1);
            $startedAt = $stopPoints[0]['recorded_at'];
            $endedAt = $stopPoints[count($stopPoints) - 1]['recorded_at'];

            $segments[] = [
                'sequence' => $sequence++,
                'type' => SegmentType::Stop,
                'started_at' => $startedAt,
                'ended_at' => $endedAt,
                'duration_seconds' => max(0, $endedAt->getTimestamp() - $startedAt->getTimestamp()),
                'latitude' => $stop['latitude'],
                'longitude' => $stop['longitude'],
                'distance_meters' => 0.0,
                'point_count' => count($stopPoints),
                'path_polyline' => null,
            ];

            $cursor = $stopEnd + 1;
            $prevStopEndIndex = $stopEnd;
        }

        if ($cursor < $count) {
            $pathStart = $prevStopEndIndex ?? $cursor;
            $exclusiveCount = $count - $cursor;

            $moveSegment = $this->buildMoveSegment(
                $sequence++,
                array_slice($points, $pathStart),
                $exclusiveCount,
                $tolerance,
            );
            $totalDistance += $moveSegment['distance_meters'];
            $segments[] = $moveSegment;
        }

        $allCoords = array_map(fn (array $p): array => [$p['lat'], $p['lng']], $points);
        $simplifiedTrack = TrackSimplifier::simplify($allCoords, $tolerance);

        return new ShiftDayAnalysis(
            pingCount: $count,
            distanceMeters: round($totalDistance, 2),
            firstPingAt: $points[0]['recorded_at'],
            lastPingAt: $points[$count - 1]['recorded_at'],
            trackPolyline: Polyline::encode($simplifiedTrack),
            segments: $segments,
        );
    }

    /**
     * Build a single movement segment from its boundary-inclusive slice of points.
     *
     * @param  list<array{lat: float, lng: float, recorded_at: CarbonImmutable}>  $pathSlice
     * @return array{
     *     sequence: int,
     *     type: SegmentType,
     *     started_at: CarbonImmutable,
     *     ended_at: CarbonImmutable,
     *     duration_seconds: int,
     *     latitude: null,
     *     longitude: null,
     *     distance_meters: float,
     *     point_count: int,
     *     path_polyline: string
     * }
     */
    private function buildMoveSegment(
        int $sequence,
        array $pathSlice,
        int $exclusivePointCount,
        float $tolerance,
    ): array {
        $startedAt = $pathSlice[0]['recorded_at'];
        $endedAt = $pathSlice[count($pathSlice) - 1]['recorded_at'];
        $coords = array_map(fn (array $p): array => [$p['lat'], $p['lng']], $pathSlice);
        $simplified = TrackSimplifier::simplify($coords, $tolerance);

        return [
            'sequence' => $sequence,
            'type' => SegmentType::Move,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'duration_seconds' => max(0, $endedAt->getTimestamp() - $startedAt->getTimestamp()),
            'latitude' => null,
            'longitude' => null,
            'distance_meters' => round(GeoMath::pathDistanceMeters($coords), 2),
            'point_count' => $exclusivePointCount,
            'path_polyline' => Polyline::encode($simplified),
        ];
    }
}
