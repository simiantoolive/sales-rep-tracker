<?php

namespace App\Services\Tracking;

use App\Enums\SegmentType;
use App\Support\Geo\GeoMath;
use App\Support\Geo\TrackSimplifier;
use Illuminate\Container\Attributes\Config;

/**
 * Turns a day of raw points into a timeline of stops and moves.
 */
final class DayAnalyzer
{
    public function __construct(
        private StopDetector $stopDetector,
        #[Config('tracking.simplify_tolerance_meters')] private float $simplifyToleranceMeters,
    ) {}

    /**
     * @param  list<array{lat: float, lng: float, at: int}>  $points  Chronologically ordered points.
     */
    public function analyze(array $points, string $source = DayAnalysis::SOURCE_LIVE): DayAnalysis
    {
        $pointCount = count($points);
        $segments = [];
        $cursor = 0;

        foreach ($this->stopDetector->detect($points) as $stop) {
            if ($stop['start_index'] > $cursor) {
                $segments[] = $this->moveBetween($points, $cursor, $stop['start_index']);
            }

            $segments[] = [
                'type' => SegmentType::Stop,
                'started_at' => $stop['started_at'],
                'ended_at' => $stop['ended_at'],
                'duration_seconds' => $stop['ended_at'] - $stop['started_at'],
                'lat' => round($stop['lat'], 6),
                'lng' => round($stop['lng'], 6),
                'distance_meters' => 0,
                'point_count' => $stop['point_count'],
                'path' => [],
            ];

            $cursor = $stop['end_index'];
        }

        if ($pointCount >= 2 && $cursor < $pointCount - 1) {
            $segments[] = $this->moveBetween($points, $cursor, $pointCount - 1);
        }

        $distanceMeters = array_sum(array_column(
            array_filter($segments, fn (array $segment): bool => $segment['type'] === SegmentType::Move),
            'distance_meters',
        ));

        return new DayAnalysis(
            segments: $segments,
            track: $this->simplifiedPath($points),
            pingCount: $pointCount,
            distanceMeters: (int) $distanceMeters,
            firstPingAt: $points[0]['at'] ?? null,
            lastPingAt: $pointCount > 0 ? $points[$pointCount - 1]['at'] : null,
            source: $source,
        );
    }

    /**
     * A movement segment from the last point of one stop to the first point of the next.
     *
     * @param  list<array{lat: float, lng: float, at: int}>  $points
     * @return array{type: SegmentType, started_at: int, ended_at: int, duration_seconds: int, lat: null, lng: null, distance_meters: int, point_count: int, path: list<array{lat: float, lng: float}>}
     */
    private function moveBetween(array $points, int $fromIndex, int $toIndex): array
    {
        $slice = array_slice($points, $fromIndex, $toIndex - $fromIndex + 1);
        $distance = 0.0;

        for ($index = 1, $sliceCount = count($slice); $index < $sliceCount; $index++) {
            $distance += GeoMath::distanceMeters(
                $slice[$index - 1]['lat'],
                $slice[$index - 1]['lng'],
                $slice[$index]['lat'],
                $slice[$index]['lng'],
            );
        }

        return [
            'type' => SegmentType::Move,
            'started_at' => $points[$fromIndex]['at'],
            'ended_at' => $points[$toIndex]['at'],
            'duration_seconds' => $points[$toIndex]['at'] - $points[$fromIndex]['at'],
            'lat' => null,
            'lng' => null,
            'distance_meters' => (int) round($distance),
            'point_count' => count($slice),
            'path' => $this->simplifiedPath($slice),
        ];
    }

    /**
     * @param  list<array{lat: float, lng: float, at: int}>  $points
     * @return list<array{lat: float, lng: float}>
     */
    private function simplifiedPath(array $points): array
    {
        return array_map(
            fn (array $point): array => ['lat' => $point['lat'], 'lng' => $point['lng']],
            TrackSimplifier::simplify($points, $this->simplifyToleranceMeters),
        );
    }
}
