<?php

namespace App\Support\Geo;

/**
 * Iterative Douglas-Peucker line simplification with a tolerance in meters.
 */
final class TrackSimplifier
{
    private const METERS_PER_DEGREE = 111320.0;

    /**
     * @template TPoint of array{lat: float, lng: float}
     *
     * @param  list<TPoint>  $points
     * @return list<TPoint>
     */
    public static function simplify(array $points, float $toleranceMeters): array
    {
        $pointCount = count($points);

        if ($pointCount < 3) {
            return $points;
        }

        $shouldKeep = array_fill(0, $pointCount, false);
        $shouldKeep[0] = true;
        $shouldKeep[$pointCount - 1] = true;
        $pendingRanges = [[0, $pointCount - 1]];

        while ($pendingRanges !== []) {
            [$startIndex, $endIndex] = array_pop($pendingRanges);
            $furthestDistance = 0.0;
            $furthestIndex = null;

            for ($index = $startIndex + 1; $index < $endIndex; $index++) {
                $distance = self::distanceToSegment($points[$index], $points[$startIndex], $points[$endIndex]);

                if ($distance > $furthestDistance) {
                    $furthestDistance = $distance;
                    $furthestIndex = $index;
                }
            }

            if ($furthestIndex !== null && $furthestDistance > $toleranceMeters) {
                $shouldKeep[$furthestIndex] = true;
                $pendingRanges[] = [$startIndex, $furthestIndex];
                $pendingRanges[] = [$furthestIndex, $endIndex];
            }
        }

        $simplified = [];

        foreach ($points as $index => $point) {
            if ($shouldKeep[$index]) {
                $simplified[] = $point;
            }
        }

        return $simplified;
    }

    /**
     * Distance in meters from a point to a segment, using a local
     * equirectangular projection (accurate over short distances).
     *
     * @param  array{lat: float, lng: float}  $point
     * @param  array{lat: float, lng: float}  $segmentStart
     * @param  array{lat: float, lng: float}  $segmentEnd
     */
    private static function distanceToSegment(array $point, array $segmentStart, array $segmentEnd): float
    {
        $metersPerDegreeLng = self::METERS_PER_DEGREE * cos(deg2rad($segmentStart['lat']));

        $pointX = ($point['lng'] - $segmentStart['lng']) * $metersPerDegreeLng;
        $pointY = ($point['lat'] - $segmentStart['lat']) * self::METERS_PER_DEGREE;
        $endX = ($segmentEnd['lng'] - $segmentStart['lng']) * $metersPerDegreeLng;
        $endY = ($segmentEnd['lat'] - $segmentStart['lat']) * self::METERS_PER_DEGREE;

        $segmentLengthSquared = $endX ** 2 + $endY ** 2;

        if ($segmentLengthSquared === 0.0) {
            return hypot($pointX, $pointY);
        }

        $projection = max(0.0, min(1.0, ($pointX * $endX + $pointY * $endY) / $segmentLengthSquared));

        return hypot($pointX - $projection * $endX, $pointY - $projection * $endY);
    }
}
