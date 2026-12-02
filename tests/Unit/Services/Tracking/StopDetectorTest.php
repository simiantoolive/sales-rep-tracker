<?php

namespace Tests\Unit\Services\Tracking;

use App\Services\Tracking\StopDetector;
use App\Support\Geo\GeoMath;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class StopDetectorTest extends TestCase
{
    public function test_detects_a_qualifying_stop_lasting_at_least_15_minutes_within_50_meters(): void
    {
        $start = CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC');
        $points = [];

        // 20 minutes stationary with ~6 m jitter.
        for ($i = 0; $i <= 40; $i++) {
            $points[] = [
                'lat' => 12.971000 + sin($i) * 0.00005,
                'lng' => 77.592000 + cos($i) * 0.00005,
                'recorded_at' => $start->addSeconds($i * 30),
            ];
        }

        $stops = (new StopDetector)->detect($points, 50.0, 900, 300);

        $this->assertCount(1, $stops);
        $this->assertSame(0, $stops[0]['start_index']);
        $this->assertSame(40, $stops[0]['end_index']);

        foreach ($points as $point) {
            $this->assertLessThanOrEqual(
                50.0,
                GeoMath::haversineMeters($point['lat'], $point['lng'], $stops[0]['latitude'], $stops[0]['longitude']),
            );
        }
    }

    public function test_ignores_short_pauses_under_15_minutes(): void
    {
        $start = CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC');
        $points = [];

        // 10-minute pause (< 900 seconds).
        for ($i = 0; $i <= 20; $i++) {
            $points[] = [
                'lat' => 12.971000,
                'lng' => 77.592000,
                'recorded_at' => $start->addSeconds($i * 30),
            ];
        }

        $this->assertSame([], (new StopDetector)->detect($points, 50.0, 900, 300));
    }

    public function test_does_not_treat_slow_continuous_movement_as_a_stop_due_to_centroid_drift(): void
    {
        $start = CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC');
        $points = [];

        // Walk steadily north by ~4.4 m every 30 s for 30 minutes (~267 m total).
        // A naive running-centroid algorithm would drift along and falsely emit a stop.
        for ($i = 0; $i <= 60; $i++) {
            $points[] = [
                'lat' => 12.970000 + ($i * 0.00004),
                'lng' => 77.592000,
                'recorded_at' => $start->addSeconds($i * 30),
            ];
        }

        $this->assertSame([], (new StopDetector)->detect($points, 50.0, 900, 300));
    }

    public function test_does_not_bridge_a_large_gps_gap_into_a_stop(): void
    {
        $start = CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC');

        // Two readings 20 minutes apart with a 20-minute telemetry blackout between them.
        $points = [
            ['lat' => 12.971000, 'lng' => 77.592000, 'recorded_at' => $start],
            ['lat' => 12.971000, 'lng' => 77.592000, 'recorded_at' => $start->addMinutes(20)],
        ];

        $this->assertSame([], (new StopDetector)->detect($points, 50.0, 900, 300));
    }
}
