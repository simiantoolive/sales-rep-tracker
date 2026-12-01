<?php

namespace Tests\Concerns;

/**
 * Builds synthetic tracks as analysis points (one ping every 30 seconds).
 */
trait BuildsTracks
{
    private static float $metersPerDegree = 111320.0;

    /**
     * @return list<array{lat: float, lng: float, at: int}>
     */
    protected function stationary(int $start, int $minutes, float $lat, float $lng, float $jitterMeters = 5): array
    {
        $points = [];

        for ($second = 0; $second <= $minutes * 60; $second += 30) {
            $angle = $second / 30 * 2.4;
            $points[] = [
                'lat' => $lat + sin($angle) * $jitterMeters / self::$metersPerDegree,
                'lng' => $lng + cos($angle) * $jitterMeters / self::$metersPerDegree,
                'at' => $start + $second,
            ];
        }

        return $points;
    }

    /**
     * Walks due north at roughly 1.3 m/s by default.
     *
     * @return list<array{lat: float, lng: float, at: int}>
     */
    protected function walk(int $start, int $minutes, float $fromLat, float $fromLng, float $metersPerPing = 40): array
    {
        $points = [];

        for ($step = 1; $step <= $minutes * 2; $step++) {
            $points[] = [
                'lat' => $fromLat + $step * $metersPerPing / self::$metersPerDegree,
                'lng' => $fromLng,
                'at' => $start + ($step - 1) * 30,
            ];
        }

        return $points;
    }
}
