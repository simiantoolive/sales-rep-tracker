<?php

namespace App\Support\Geo;

final class GeoMath
{
    public const EARTH_RADIUS_METERS = 6371008.8;

    /**
     * Great-circle distance between two coordinates using the haversine formula.
     */
    public static function distanceMeters(float $fromLat, float $fromLng, float $toLat, float $toLng): float
    {
        $deltaLat = deg2rad($toLat - $fromLat);
        $deltaLng = deg2rad($toLng - $fromLng);

        $a = sin($deltaLat / 2) ** 2
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat)) * sin($deltaLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_METERS * asin(min(1.0, sqrt($a)));
    }

    /**
     * Ray-casting point-in-polygon test. Treats coordinates as planar, which
     * is accurate for city-scale zones that do not cross the antimeridian.
     *
     * @param  list<array{lat: float, lng: float}>  $polygon
     */
    public static function pointInPolygon(float $lat, float $lng, array $polygon): bool
    {
        $isInside = false;
        $vertexCount = count($polygon);

        for ($current = 0, $previous = $vertexCount - 1; $current < $vertexCount; $previous = $current++) {
            $currentLat = $polygon[$current]['lat'];
            $currentLng = $polygon[$current]['lng'];
            $previousLat = $polygon[$previous]['lat'];
            $previousLng = $polygon[$previous]['lng'];

            $crossesRay = ($currentLat > $lat) !== ($previousLat > $lat)
                && $lng < ($previousLng - $currentLng) * ($lat - $currentLat) / ($previousLat - $currentLat) + $currentLng;

            if ($crossesRay) {
                $isInside = ! $isInside;
            }
        }

        return $isInside;
    }

    /**
     * @param  list<array{lat: float, lng: float}>  $points
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}
     */
    public static function boundingBox(array $points): array
    {
        $latitudes = array_column($points, 'lat');
        $longitudes = array_column($points, 'lng');

        return [
            'min_lat' => min($latitudes),
            'max_lat' => max($latitudes),
            'min_lng' => min($longitudes),
            'max_lng' => max($longitudes),
        ];
    }

    /**
     * Removes consecutive duplicate vertices and an explicit closing vertex.
     *
     * @param  list<array{lat: float, lng: float}>  $polygon
     * @return list<array{lat: float, lng: float}>
     */
    public static function normalizePolygon(array $polygon): array
    {
        $normalized = [];

        foreach ($polygon as $vertex) {
            $previous = end($normalized);

            if ($previous === false || $previous['lat'] !== $vertex['lat'] || $previous['lng'] !== $vertex['lng']) {
                $normalized[] = $vertex;
            }
        }

        while (count($normalized) > 1 && $normalized[0] == end($normalized)) {
            array_pop($normalized);
        }

        return $normalized;
    }

    /**
     * Absolute planar (shoelace) area in square degrees; 0 for collinear shapes.
     *
     * @param  list<array{lat: float, lng: float}>  $polygon
     */
    public static function planarArea(array $polygon): float
    {
        $sum = 0.0;
        $vertexCount = count($polygon);

        for ($current = 0, $previous = $vertexCount - 1; $current < $vertexCount; $previous = $current++) {
            $sum += $polygon[$previous]['lng'] * $polygon[$current]['lat'] - $polygon[$current]['lng'] * $polygon[$previous]['lat'];
        }

        return abs($sum) / 2;
    }

    /**
     * Whether any two non-adjacent edges touch or cross (bow-tie shapes etc.).
     *
     * @param  list<array{lat: float, lng: float}>  $polygon
     */
    public static function isSelfIntersecting(array $polygon): bool
    {
        $vertexCount = count($polygon);

        for ($first = 0; $first < $vertexCount; $first++) {
            $firstEnd = ($first + 1) % $vertexCount;

            for ($second = $first + 1; $second < $vertexCount; $second++) {
                $secondEnd = ($second + 1) % $vertexCount;

                if ($second === $firstEnd || $secondEnd === $first) {
                    continue;
                }

                if (self::segmentsIntersect($polygon[$first], $polygon[$firstEnd], $polygon[$second], $polygon[$secondEnd])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array{lat: float, lng: float}  $a
     * @param  array{lat: float, lng: float}  $b
     * @param  array{lat: float, lng: float}  $c
     * @param  array{lat: float, lng: float}  $d
     */
    private static function segmentsIntersect(array $a, array $b, array $c, array $d): bool
    {
        $abc = self::orientation($a, $b, $c);
        $abd = self::orientation($a, $b, $d);
        $cda = self::orientation($c, $d, $a);
        $cdb = self::orientation($c, $d, $b);

        if ($abc * $abd < 0 && $cda * $cdb < 0) {
            return true;
        }

        return ($abc === 0 && self::onSegment($a, $b, $c))
            || ($abd === 0 && self::onSegment($a, $b, $d))
            || ($cda === 0 && self::onSegment($c, $d, $a))
            || ($cdb === 0 && self::onSegment($c, $d, $b));
    }

    /**
     * @param  array{lat: float, lng: float}  $a
     * @param  array{lat: float, lng: float}  $b
     * @param  array{lat: float, lng: float}  $c
     */
    private static function orientation(array $a, array $b, array $c): int
    {
        $cross = ($b['lng'] - $a['lng']) * ($c['lat'] - $a['lat']) - ($b['lat'] - $a['lat']) * ($c['lng'] - $a['lng']);

        return abs($cross) < 1e-18 ? 0 : ($cross > 0 ? 1 : -1);
    }

    /**
     * Whether collinear point $p lies on segment $a-$b.
     *
     * @param  array{lat: float, lng: float}  $a
     * @param  array{lat: float, lng: float}  $b
     * @param  array{lat: float, lng: float}  $p
     */
    private static function onSegment(array $a, array $b, array $p): bool
    {
        return $p['lng'] >= min($a['lng'], $b['lng']) && $p['lng'] <= max($a['lng'], $b['lng'])
            && $p['lat'] >= min($a['lat'], $b['lat']) && $p['lat'] <= max($a['lat'], $b['lat']);
    }
}
