<?php

namespace Tests\Unit;

use App\Services\Tracking\StopDetector;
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
}
