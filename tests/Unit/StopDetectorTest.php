<?php

namespace Tests\Unit;

use App\Services\Tracking\StopDetector;
use App\Support\Geo\GeoMath;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsTracks;

class StopDetectorTest extends TestCase
{
    use BuildsTracks;

    private StopDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->detector = new StopDetector(radiusMeters: 50, minDurationMinutes: 15);
    }

    public function test_staying_put_for_twenty_minutes_is_one_stop(): void
    {
        $points = $this->stationary(start: 0, minutes: 20, lat: 6.9271, lng: 79.8612);

        $stops = $this->detector->detect($points);

        $this->assertCount(1, $stops);
        $this->assertSame(20 * 60, $stops[0]['ended_at'] - $stops[0]['started_at']);
        $this->assertEqualsWithDelta(6.9271, $stops[0]['lat'], 0.0001);
    }

    public function test_staying_exactly_fifteen_minutes_counts_as_a_stop(): void
    {
        $this->assertCount(1, $this->detector->detect($this->stationary(start: 0, minutes: 15, lat: 6.9271, lng: 79.8612)));
    }

    public function test_staying_fourteen_minutes_is_not_a_stop(): void
    {
        $this->assertSame([], $this->detector->detect($this->stationary(start: 0, minutes: 14, lat: 6.9271, lng: 79.8612)));
    }

    public function test_gps_jitter_within_the_radius_does_not_break_a_stop(): void
    {
        $points = $this->stationary(start: 0, minutes: 30, lat: 6.9271, lng: 79.8612, jitterMeters: 20);

        $this->assertCount(1, $this->detector->detect($points));
    }

    public function test_continuous_walking_produces_no_stops(): void
    {
        $points = $this->walk(start: 0, minutes: 60, fromLat: 6.9271, fromLng: 79.8612);

        $this->assertSame([], $this->detector->detect($points));
    }

    public function test_walking_between_two_stops_finds_both(): void
    {
        $firstStop = $this->stationary(start: 0, minutes: 20, lat: 6.9271, lng: 79.8612);
        $walk = $this->walk(start: 20 * 60 + 30, minutes: 10, fromLat: 6.9271, fromLng: 79.8612);
        $last = end($walk);
        $secondStop = $this->stationary(start: $last['at'] + 30, minutes: 25, lat: $last['lat'], lng: $last['lng']);

        $stops = $this->detector->detect([...$firstStop, ...$walk, ...$secondStop]);

        $this->assertCount(2, $stops);
        $this->assertGreaterThanOrEqual(25 * 60, $stops[1]['ended_at'] - $stops[1]['started_at']);
    }

    public function test_drifting_more_than_the_radius_is_not_a_stop(): void
    {
        $points = $this->walk(start: 0, minutes: 30, fromLat: 6.9271, fromLng: 79.8612, metersPerPing: 4);

        $this->assertSame([], $this->detector->detect($points));
    }

    /**
     * Each ping lands 49.9 m ahead of the running centroid, so a centroid-only
     * check accepts every ping while the track covers ~196 m in 15 minutes.
     */
    public function test_creeping_away_from_a_running_centroid_is_not_a_stop(): void
    {
        $points = $this->creepAheadOfCentroid(pings: 31, leadMeters: 49.9);
        $distanceTravelled = GeoMath::distanceMeters($points[0]['lat'], $points[0]['lng'], $points[30]['lat'], $points[30]['lng']);

        $stops = $this->detector->detect($points);

        $this->assertGreaterThan(190, $distanceTravelled);
        $this->assertSame([], $stops);
    }

    public function test_every_point_of_a_stop_is_within_the_radius_of_its_reported_centre(): void
    {
        $tracks = [
            'creeping drift' => $this->creepAheadOfCentroid(pings: 120, leadMeters: 49.9),
            'slow linear drift' => $this->walk(start: 0, minutes: 60, fromLat: 6.9271, fromLng: 79.8612, metersPerPing: 1.5),
            'heavy jitter' => $this->stationary(start: 0, minutes: 40, lat: 6.9271, lng: 79.8612, jitterMeters: 45),
            'stop then drift then stop' => [
                ...$this->stationary(start: 0, minutes: 20, lat: 6.9271, lng: 79.8612),
                ...$this->walk(start: 20 * 60 + 30, minutes: 20, fromLat: 6.9271, fromLng: 79.8612, metersPerPing: 3),
            ],
        ];

        foreach ($tracks as $label => $points) {
            foreach ($this->detector->detect($points) as $stop) {
                for ($index = $stop['start_index']; $index <= $stop['end_index']; $index++) {
                    $distance = GeoMath::distanceMeters(
                        round($stop['lat'], 6),
                        round($stop['lng'], 6),
                        $points[$index]['lat'],
                        $points[$index]['lng'],
                    );

                    $this->assertLessThanOrEqual(50.0, $distance, "{$label}: ping {$index} is {$distance} m from the reported centre.");
                }
            }
        }
    }

    public function test_heavy_jitter_inside_the_radius_is_still_one_stop(): void
    {
        $points = $this->stationary(start: 0, minutes: 40, lat: 6.9271, lng: 79.8612, jitterMeters: 35);

        $this->assertCount(1, $this->detector->detect($points));
    }

    /**
     * @return list<array{lat: float, lng: float, at: int}>
     */
    private function creepAheadOfCentroid(int $pings, float $leadMeters): array
    {
        $metersPerDegree = 111320.0;
        $points = [['lat' => 6.9271, 'lng' => 79.8612, 'at' => 0]];
        $centroidNorth = 0.0;

        for ($index = 1; $index < $pings; $index++) {
            $north = $centroidNorth + $leadMeters;
            $points[] = ['lat' => 6.9271 + $north / $metersPerDegree, 'lng' => 79.8612, 'at' => $index * 30];
            $centroidNorth = ($centroidNorth * $index + $north) / ($index + 1);
        }

        return $points;
    }
}
