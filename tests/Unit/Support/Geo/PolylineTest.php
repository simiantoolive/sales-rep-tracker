<?php

namespace Tests\Unit\Support\Geo;

use App\Support\Geo\Polyline;
use App\Support\Geo\TrackSimplifier;
use PHPUnit\Framework\TestCase;

class PolylineTest extends TestCase
{
    public function test_encodes_and_decodes_standard_google_polyline_vector(): void
    {
        $points = [
            [38.5, -120.2],
            [40.7, -120.95],
            [43.252, -126.453],
        ];

        $encoded = Polyline::encode($points);

        $this->assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', $encoded);

        $decoded = Polyline::decode($encoded);
        $this->assertCount(3, $decoded);
        foreach ($points as $i => [$lat, $lng]) {
            $this->assertEqualsWithDelta($lat, $decoded[$i][0], 1e-5);
            $this->assertEqualsWithDelta($lng, $decoded[$i][1], 1e-5);
        }
    }

    public function test_track_simplifier_removes_collinear_points_and_keeps_turns(): void
    {
        $points = [
            [12.9700, 77.5900],
            [12.9710, 77.5900],
            [12.9720, 77.5900],
            [12.9730, 77.5900],
            [12.9730, 77.5920],
            [12.9730, 77.5940],
        ];

        $simplified = TrackSimplifier::simplify($points, 10.0);

        $this->assertSame([
            [12.9700, 77.5900],
            [12.9730, 77.5900],
            [12.9730, 77.5940],
        ], $simplified);
    }
}
