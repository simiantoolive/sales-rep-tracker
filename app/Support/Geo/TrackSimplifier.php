<?php

namespace App\Support\Geo;

/**
 * Iterative Douglas–Peucker polyline simplification in metres.
 */
final class TrackSimplifier
{
    /**
     * Simplify an ordered list of [lat, lng] coordinates while preserving endpoints.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function simplify(array $points, float $toleranceMeters = 10.0): array
    {
        $count = count($points);

        if ($count <= 2 || $toleranceMeters <= 0.0) {
            return $points;
        }

        $keep = array_fill(0, $count, false);
        $keep[0] = true;
        $keep[$count - 1] = true;

        $stack = [[0, $count - 1]];

        while ($stack !== []) {
            [$startIdx, $endIdx] = array_pop($stack);

            $maxDistance = -1.0;
            $farthestIdx = $startIdx;

            for ($i = $startIdx + 1; $i < $endIdx; $i++) {
                $distance = GeoMath::perpendicularDistanceMeters(
                    $points[$i],
                    $points[$startIdx],
                    $points[$endIdx],
                );

                if ($distance > $maxDistance) {
                    $maxDistance = $distance;
                    $farthestIdx = $i;
                }
            }

            if ($maxDistance > $toleranceMeters) {
                $keep[$farthestIdx] = true;
                $stack[] = [$startIdx, $farthestIdx];
                $stack[] = [$farthestIdx, $endIdx];
            }
        }

        $simplified = [];
        for ($i = 0; $i < $count; $i++) {
            if ($keep[$i]) {
                $simplified[] = $points[$i];
            }
        }

        return $simplified;
    }
}
