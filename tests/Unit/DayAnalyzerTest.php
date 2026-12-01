<?php

namespace Tests\Unit;

use App\Enums\SegmentType;
use App\Services\Tracking\DayAnalyzer;
use App\Services\Tracking\StopDetector;
use PHPUnit\Framework\TestCase;
use Tests\Concerns\BuildsTracks;

class DayAnalyzerTest extends TestCase
{
    use BuildsTracks;

    private DayAnalyzer $analyzer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->analyzer = new DayAnalyzer(new StopDetector(radiusMeters: 50, minDurationMinutes: 15), simplifyToleranceMeters: 5);
    }

    public function test_it_builds_an_ordered_timeline_of_stops_and_moves(): void
    {
        $firstStop = $this->stationary(start: 0, minutes: 20, lat: 6.9271, lng: 79.8612);
        $walk = $this->walk(start: 20 * 60 + 30, minutes: 10, fromLat: 6.9271, fromLng: 79.8612);
        $last = end($walk);
        $secondStop = $this->stationary(start: $last['at'] + 30, minutes: 20, lat: $last['lat'], lng: $last['lng']);

        $analysis = $this->analyzer->analyze([...$firstStop, ...$walk, ...$secondStop]);

        $this->assertSame(
            [SegmentType::Stop, SegmentType::Move, SegmentType::Stop],
            array_column($analysis->segments, 'type'),
        );
        $this->assertCount(2, $analysis->stops());
        // 20 walking pings x 40 m, minus the edge pings absorbed by each stop's 50 m radius.
        $this->assertEqualsWithDelta(760, $analysis->distanceMeters, 60);
        $this->assertSame($firstStop[0]['at'], $analysis->firstPingAt);
    }

    public function test_simplified_track_is_much_smaller_than_the_raw_track(): void
    {
        $points = $this->walk(start: 0, minutes: 60, fromLat: 6.9271, fromLng: 79.8612);

        $analysis = $this->analyzer->analyze($points);

        $this->assertCount(120, $points);
        $this->assertCount(2, $analysis->track);
        $this->assertSame([SegmentType::Move], array_column($analysis->segments, 'type'));
    }

    public function test_an_empty_day_has_no_segments(): void
    {
        $analysis = $this->analyzer->analyze([]);

        $this->assertSame([], $analysis->segments);
        $this->assertSame(0, $analysis->distanceMeters);
        $this->assertNull($analysis->firstPingAt);
    }
}
