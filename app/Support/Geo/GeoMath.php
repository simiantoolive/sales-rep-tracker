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
}
