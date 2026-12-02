<?php

namespace Tests\Unit\Support\Geo;

use App\Support\Geo\GeoMath;
use PHPUnit\Framework\TestCase;

class GeoMathTest extends TestCase
{
    public function test_haversine_returns_zero_for_identical_points(): void
    {
        $this->assertSame(0.0, GeoMath::haversineMeters(12.971599, 77.594566, 12.971599, 77.594566));
    }

    public function test_haversine_measures_one_degree_of_latitude_as_about_111km(): void
    {
        $meters = GeoMath::haversineMeters(0.0, 0.0, 1.0, 0.0);

        $this->assertEqualsWithDelta(111_195.0, $meters, 100.0);
    }

    public function test_path_distance_sums_consecutive_segments(): void
    {
        $ab = GeoMath::haversineMeters(12.970, 77.590, 12.971, 77.590);
        $bc = GeoMath::haversineMeters(12.971, 77.590, 12.971, 77.591);

        $total = GeoMath::pathDistanceMeters([
            [12.970, 77.590],
            [12.971, 77.590],
            [12.971, 77.591],
        ]);

        $this->assertEqualsWithDelta($ab + $bc, $total, 1e-6);
    }

    public function test_perpendicular_distance_is_near_zero_for_collinear_midpoint(): void
    {
        $distance = GeoMath::perpendicularDistanceMeters(
            [12.975, 77.595],
            [12.970, 77.590],
            [12.980, 77.600],
        );

        $this->assertLessThan(0.5, $distance);
    }
}
