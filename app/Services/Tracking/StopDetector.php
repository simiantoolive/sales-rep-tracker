<?php

namespace App\Services\Tracking;

use App\Support\Geo\GeoMath;
use Illuminate\Container\Attributes\Config;

/**
 * Finds places where a rep stayed within a radius for at least a minimum duration.
 *
 * Points are grown into a cluster while each new point stays within the radius
 * of the cluster's running centroid. A cluster that spans the minimum duration
 * becomes a stop; otherwise the window slides forward by one point.
 */
final class StopDetector
{
    public function __construct(
        #[Config('tracking.stop_radius_meters')] private float $radiusMeters,
        #[Config('tracking.stop_min_duration_minutes')] private int $minDurationMinutes,
    ) {}

    /**
     * @param  list<array{lat: float, lng: float, at: int}>  $points  Chronologically ordered points.
     * @return list<array{start_index: int, end_index: int, started_at: int, ended_at: int, lat: float, lng: float, point_count: int}>
     */
    public function detect(array $points): array
    {
        $minDurationSeconds = $this->minDurationMinutes * 60;
        $pointCount = count($points);
        $stops = [];
        $startIndex = 0;

        while ($startIndex < $pointCount) {
            $latitudeSum = $points[$startIndex]['lat'];
            $longitudeSum = $points[$startIndex]['lng'];
            $clusterSize = 1;
            $nextIndex = $startIndex + 1;

            while ($nextIndex < $pointCount) {
                $distanceFromCentroid = GeoMath::distanceMeters(
                    $latitudeSum / $clusterSize,
                    $longitudeSum / $clusterSize,
                    $points[$nextIndex]['lat'],
                    $points[$nextIndex]['lng'],
                );

                if ($distanceFromCentroid > $this->radiusMeters) {
                    break;
                }

                $latitudeSum += $points[$nextIndex]['lat'];
                $longitudeSum += $points[$nextIndex]['lng'];
                $clusterSize++;
                $nextIndex++;
            }

            $endIndex = $nextIndex - 1;
            $duration = $points[$endIndex]['at'] - $points[$startIndex]['at'];

            if ($duration >= $minDurationSeconds) {
                $stops[] = [
                    'start_index' => $startIndex,
                    'end_index' => $endIndex,
                    'started_at' => $points[$startIndex]['at'],
                    'ended_at' => $points[$endIndex]['at'],
                    'lat' => $latitudeSum / $clusterSize,
                    'lng' => $longitudeSum / $clusterSize,
                    'point_count' => $clusterSize,
                ];

                $startIndex = $nextIndex;
            } else {
                $startIndex++;
            }
        }

        return $stops;
    }

    public function radiusMeters(): float
    {
        return $this->radiusMeters;
    }

    public function minDurationMinutes(): int
    {
        return $this->minDurationMinutes;
    }
}
