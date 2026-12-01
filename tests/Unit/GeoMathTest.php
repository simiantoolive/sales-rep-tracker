<?php

namespace Tests\Unit;

use App\Support\Geo\GeoMath;
use PHPUnit\Framework\TestCase;

class GeoMathTest extends TestCase
{
    public function test_distance_between_identical_points_is_zero(): void
    {
        $this->assertSame(0.0, GeoMath::distanceMeters(6.9271, 79.8612, 6.9271, 79.8612));
    }

    public function test_one_thousandth_of_a_degree_of_latitude_is_about_111_meters(): void
    {
        $this->assertEqualsWithDelta(111.2, GeoMath::distanceMeters(6.9271, 79.8612, 6.9281, 79.8612), 0.5);
    }

    public function test_point_in_polygon_detects_inside_and_outside_points(): void
    {
        $square = [
            ['lat' => 0.0, 'lng' => 0.0],
            ['lat' => 0.0, 'lng' => 1.0],
            ['lat' => 1.0, 'lng' => 1.0],
            ['lat' => 1.0, 'lng' => 0.0],
        ];

        $this->assertTrue(GeoMath::pointInPolygon(0.5, 0.5, $square));
        $this->assertFalse(GeoMath::pointInPolygon(1.5, 0.5, $square));
        $this->assertFalse(GeoMath::pointInPolygon(0.5, -0.1, $square));
    }

    public function test_point_in_polygon_handles_concave_shapes(): void
    {
        $lShape = [
            ['lat' => 0.0, 'lng' => 0.0],
            ['lat' => 0.0, 'lng' => 2.0],
            ['lat' => 1.0, 'lng' => 2.0],
            ['lat' => 1.0, 'lng' => 1.0],
            ['lat' => 2.0, 'lng' => 1.0],
            ['lat' => 2.0, 'lng' => 0.0],
        ];

        $this->assertTrue(GeoMath::pointInPolygon(1.5, 0.5, $lShape));
        $this->assertFalse(GeoMath::pointInPolygon(1.5, 1.5, $lShape));
    }

    public function test_bounding_box_spans_all_points(): void
    {
        $box = GeoMath::boundingBox([
            ['lat' => 1.0, 'lng' => 5.0],
            ['lat' => -2.0, 'lng' => 7.0],
            ['lat' => 3.0, 'lng' => 6.0],
        ]);

        $this->assertSame(['min_lat' => -2.0, 'max_lat' => 3.0, 'min_lng' => 5.0, 'max_lng' => 7.0], $box);
    }
}
