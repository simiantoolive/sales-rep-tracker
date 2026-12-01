<?php

namespace Tests\Unit;

use App\Support\Geo\Polyline;
use App\Support\Geo\TrackSimplifier;
use PHPUnit\Framework\TestCase;

class PolylineTest extends TestCase
{
    public function test_it_matches_the_google_reference_encoding(): void
    {
        $points = [
            ['lat' => 38.5, 'lng' => -120.2],
            ['lat' => 40.7, 'lng' => -120.95],
            ['lat' => 43.252, 'lng' => -126.453],
        ];

        $this->assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', Polyline::encode($points, 5));
        $this->assertEquals($points, Polyline::decode('_p~iF~ps|U_ulLnnqC_mqNvxq`@', 5));
    }

    public function test_round_trip_preserves_six_decimal_places(): void
    {
        $points = [
            ['lat' => 6.927079, 'lng' => 79.861244],
            ['lat' => 6.927512, 'lng' => 79.860981],
            ['lat' => -33.868820, 'lng' => 151.209296],
        ];

        foreach (Polyline::decode(Polyline::encode($points)) as $index => $decoded) {
            $this->assertEqualsWithDelta($points[$index]['lat'], $decoded['lat'], 0.0000005);
            $this->assertEqualsWithDelta($points[$index]['lng'], $decoded['lng'], 0.0000005);
        }
    }

    public function test_empty_track_encodes_to_empty_string(): void
    {
        $this->assertSame('', Polyline::encode([]));
        $this->assertSame([], Polyline::decode(''));
    }

    public function test_simplifier_drops_collinear_points_and_keeps_corners(): void
    {
        $points = [];

        for ($step = 0; $step <= 10; $step++) {
            $points[] = ['lat' => 6.9 + $step * 0.0001, 'lng' => 79.8];
        }

        for ($step = 1; $step <= 10; $step++) {
            $points[] = ['lat' => 6.901, 'lng' => 79.8 + $step * 0.0001];
        }

        $simplified = TrackSimplifier::simplify($points, 2.0);

        $this->assertCount(3, $simplified);
        $this->assertSame($points[0], $simplified[0]);
        $this->assertSame($points[10], $simplified[1]);
        $this->assertSame($points[20], $simplified[2]);
    }
}
