<?php

namespace App\Services\Tracking;

use App\Support\Geo\GeoMath;
use Illuminate\Container\Attributes\Config;

/**
 * Finds places where a rep stayed within a radius for at least a minimum duration.
 *
 * A cluster of consecutive points is grown one point at a time. A point is
 * accepted only if, after adding it, EVERY member of the cluster is still
 * within the radius of the cluster's new centroid. This invariant means the
 * reported centre of a stop is always within the radius of all its points,
 * so slow drift cannot "drag" the centroid along and turn movement into a
 * stop. A cluster spanning the minimum duration becomes a stop; otherwise the
 * window slides forward by one point.
 */
final class StopDetector
{
    /**
     * Reported centres are rounded to 6 decimals (~0.08 m worst case), so
     * clusters are built against a slightly smaller radius to keep the
     * guarantee true for the rounded coordinates that are returned.
     */
    private const ROUNDING_MARGIN_METERS = 0.1;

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
            $cluster = $this->growCluster($points, $startIndex);
            $endIndex = $cluster['end_index'];
            $duration = $points[$endIndex]['at'] - $points[$startIndex]['at'];

            if ($duration >= $minDurationSeconds) {
                $stops[] = [
                    'start_index' => $startIndex,
                    'end_index' => $endIndex,
                    'started_at' => $points[$startIndex]['at'],
                    'ended_at' => $points[$endIndex]['at'],
                    'lat' => $cluster['lat'],
                    'lng' => $cluster['lng'],
                    'point_count' => $endIndex - $startIndex + 1,
                ];

                $startIndex = $endIndex + 1;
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

    /**
     * Grows the longest cluster starting at $startIndex whose members all lie
     * within the radius of its centroid.
     *
     * To avoid re-measuring every member on each step, an upper bound on the
     * members' distance to the centroid is tracked: when the centroid shifts
     * by d, no member can be more than (bound + d) away (triangle inequality).
     * Members are only re-measured exactly when that bound exceeds the radius.
     *
     * @param  list<array{lat: float, lng: float, at: int}>  $points
     * @return array{end_index: int, lat: float, lng: float}
     */
    private function growCluster(array $points, int $startIndex): array
    {
        $radius = $this->radiusMeters - self::ROUNDING_MARGIN_METERS;
        $pointCount = count($points);
        $latitudeSum = $points[$startIndex]['lat'];
        $longitudeSum = $points[$startIndex]['lng'];
        $centroidLat = $latitudeSum;
        $centroidLng = $longitudeSum;
        $clusterSize = 1;
        $distanceBound = 0.0;
        $nextIndex = $startIndex + 1;

        while ($nextIndex < $pointCount) {
            $candidate = $points[$nextIndex];
            $candidateLat = ($latitudeSum + $candidate['lat']) / ($clusterSize + 1);
            $candidateLng = ($longitudeSum + $candidate['lng']) / ($clusterSize + 1);

            $newPointDistance = GeoMath::distanceMeters($candidateLat, $candidateLng, $candidate['lat'], $candidate['lng']);

            if ($newPointDistance > $radius) {
                break;
            }

            $memberBound = $distanceBound + GeoMath::distanceMeters($centroidLat, $centroidLng, $candidateLat, $candidateLng);

            if ($memberBound > $radius) {
                $memberBound = $this->furthestMemberDistance($points, $startIndex, $nextIndex - 1, $candidateLat, $candidateLng);

                if ($memberBound > $radius) {
                    break;
                }
            }

            $latitudeSum += $candidate['lat'];
            $longitudeSum += $candidate['lng'];
            $clusterSize++;
            $centroidLat = $candidateLat;
            $centroidLng = $candidateLng;
            $distanceBound = max($memberBound, $newPointDistance);
            $nextIndex++;
        }

        return ['end_index' => $nextIndex - 1, 'lat' => $centroidLat, 'lng' => $centroidLng];
    }

    /**
     * @param  list<array{lat: float, lng: float, at: int}>  $points
     */
    private function furthestMemberDistance(array $points, int $fromIndex, int $toIndex, float $lat, float $lng): float
    {
        $furthest = 0.0;

        for ($index = $fromIndex; $index <= $toIndex; $index++) {
            $furthest = max($furthest, GeoMath::distanceMeters($lat, $lng, $points[$index]['lat'], $points[$index]['lng']));
        }

        return $furthest;
    }
}
