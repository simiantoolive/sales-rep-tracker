<?php

namespace App\Support\Geo;

/**
 * Geodesic distance and planar polygon helpers for WGS84 coordinates.
 *
 * Polygon rings are represented as an open list of [lat, lng] vertices
 * (without repeating the first vertex at the end).
 */
final class GeoMath
{
    private const EARTH_RADIUS_METERS = 6_371_000.0;

    private const EPSILON = 1e-10;

    /**
     * Great-circle distance between two coordinates in metres (Haversine).
     */
    public static function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        if ($lat1 === $lat2 && $lng1 === $lng2) {
            return 0.0;
        }

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2.0 * self::EARTH_RADIUS_METERS * asin(min(1.0, sqrt($a)));
    }

    /**
     * Sum Haversine distances along an ordered sequence of [lat, lng] points.
     *
     * @param  list<array{0: float, 1: float}>  $points
     */
    public static function pathDistanceMeters(array $points): float
    {
        $total = 0.0;
        $count = count($points);

        for ($i = 1; $i < $count; $i++) {
            $total += self::haversineMeters(
                $points[$i - 1][0],
                $points[$i - 1][1],
                $points[$i][0],
                $points[$i][1],
            );
        }

        return $total;
    }

    /**
     * Perpendicular distance in metres from a point to a line segment using
     * a local equirectangular projection centred on the segment.
     *
     * @param  array{0: float, 1: float}  $point
     * @param  array{0: float, 1: float}  $start
     * @param  array{0: float, 1: float}  $end
     */
    public static function perpendicularDistanceMeters(array $point, array $start, array $end): float
    {
        $refLat = deg2rad(($start[0] + $end[0]) / 2.0);
        $cosLat = cos($refLat);

        $ax = deg2rad($start[1]) * $cosLat * self::EARTH_RADIUS_METERS;
        $ay = deg2rad($start[0]) * self::EARTH_RADIUS_METERS;
        $bx = deg2rad($end[1]) * $cosLat * self::EARTH_RADIUS_METERS;
        $by = deg2rad($end[0]) * self::EARTH_RADIUS_METERS;
        $px = deg2rad($point[1]) * $cosLat * self::EARTH_RADIUS_METERS;
        $py = deg2rad($point[0]) * self::EARTH_RADIUS_METERS;

        $dx = $bx - $ax;
        $dy = $by - $ay;
        $lengthSquared = ($dx * $dx) + ($dy * $dy);

        if ($lengthSquared === 0.0) {
            return hypot($px - $ax, $py - $ay);
        }

        $t = max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $lengthSquared));
        $projX = $ax + $t * $dx;
        $projY = $ay + $t * $dy;

        return hypot($px - $projX, $py - $projY);
    }

    /**
     * Unsigned planar area of an open polygon ring (shoelace formula, in deg²).
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    public static function polygonArea(array $ring): float
    {
        $n = count($ring);
        if ($n < 3) {
            return 0.0;
        }

        $sum = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $j = ($i + 1) % $n;
            $sum += ($ring[$i][1] * $ring[$j][0]) - ($ring[$j][1] * $ring[$i][0]);
        }

        return abs($sum) / 2.0;
    }

    /**
     * Check whether an open polygon ring is simple (no self-intersecting edges
     * and positive area).
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    public static function isSimplePolygon(array $ring): bool
    {
        $n = count($ring);
        if ($n < 3 || self::polygonArea($ring) < self::EPSILON) {
            return false;
        }

        for ($i = 0; $i < $n; $i++) {
            $a1 = $ring[$i];
            $a2 = $ring[($i + 1) % $n];

            // Reject zero-length edges.
            if (abs($a1[0] - $a2[0]) < self::EPSILON && abs($a1[1] - $a2[1]) < self::EPSILON) {
                return false;
            }

            for ($j = $i + 2; $j < $n; $j++) {
                // First and last edges share vertex 0.
                if ($i === 0 && $j === $n - 1) {
                    continue;
                }

                $b1 = $ring[$j];
                $b2 = $ring[($j + 1) % $n];

                if (self::segmentsIntersect($a1, $a2, $b1, $b2)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Determine whether a point lies inside or on the boundary of an open polygon ring.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     */
    public static function pointInPolygon(float $lat, float $lng, array $ring): bool
    {
        $n = count($ring);
        if ($n < 3) {
            return false;
        }

        $inside = false;

        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            $yi = $ring[$i][0];
            $xi = $ring[$i][1];
            $yj = $ring[$j][0];
            $xj = $ring[$j][1];

            if (self::pointOnSegment([$lat, $lng], [$yi, $xi], [$yj, $xj])) {
                return true;
            }

            $intersects = (($yi > $lat) !== ($yj > $lat))
                && ($lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi);

            if ($intersects) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /**
     * Return sorted parametric sub-intervals [uStart, uEnd] (0 <= u <= 1) along
     * segment A -> B that lie inside (or on the boundary of) the polygon.
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  list<array{0: float, 1: float}>  $ring
     * @return list<array{0: float, 1: float}>
     */
    public static function segmentInsideIntervals(array $a, array $b, array $ring): array
    {
        $n = count($ring);
        if ($n < 3) {
            return [];
        }

        $cuts = [0.0, 1.0];

        for ($i = 0; $i < $n; $i++) {
            $c = $ring[$i];
            $d = $ring[($i + 1) % $n];
            $u = self::segmentIntersectionParameter($a, $b, $c, $d);

            if ($u !== null) {
                $cuts[] = $u;
            }
        }

        sort($cuts);

        // Deduplicate near-identical cut points.
        $uniqueCuts = [$cuts[0]];
        foreach ($cuts as $cut) {
            if ($cut - $uniqueCuts[count($uniqueCuts) - 1] > 1e-9) {
                $uniqueCuts[] = $cut;
            }
        }

        $intervals = [];
        $cutCount = count($uniqueCuts);

        for ($i = 0; $i < $cutCount - 1; $i++) {
            $u1 = $uniqueCuts[$i];
            $u2 = $uniqueCuts[$i + 1];
            $midU = ($u1 + $u2) / 2.0;

            $midLat = $a[0] + ($b[0] - $a[0]) * $midU;
            $midLng = $a[1] + ($b[1] - $a[1]) * $midU;

            if (self::pointInPolygon($midLat, $midLng, $ring)) {
                if ($intervals !== [] && abs($intervals[count($intervals) - 1][1] - $u1) < 1e-9) {
                    $intervals[count($intervals) - 1][1] = $u2;
                } else {
                    $intervals[] = [$u1, $u2];
                }
            }
        }

        return $intervals;
    }

    /**
     * Bounding box [minLat, maxLat, minLng, maxLng] of an open polygon ring.
     *
     * @param  list<array{0: float, 1: float}>  $ring
     * @return array{min_lat: float, max_lat: float, min_lng: float, max_lng: float}
     */
    public static function boundingBox(array $ring): array
    {
        $lats = array_column($ring, 0);
        $lngs = array_column($ring, 1);

        return [
            'min_lat' => min($lats),
            'max_lat' => max($lats),
            'min_lng' => min($lngs),
            'max_lng' => max($lngs),
        ];
    }

    /**
     * Check whether point P lies on segment AB.
     *
     * @param  array{0: float, 1: float}  $p
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     */
    private static function pointOnSegment(array $p, array $a, array $b): bool
    {
        $cross = ($b[1] - $a[1]) * ($p[0] - $a[0]) - ($b[0] - $a[0]) * ($p[1] - $a[1]);
        if (abs($cross) > self::EPSILON) {
            return false;
        }

        return $p[0] >= min($a[0], $b[0]) - self::EPSILON
            && $p[0] <= max($a[0], $b[0]) + self::EPSILON
            && $p[1] >= min($a[1], $b[1]) - self::EPSILON
            && $p[1] <= max($a[1], $b[1]) + self::EPSILON;
    }

    /**
     * Test whether closed segments AB and CD intersect (including collinear overlap).
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     * @param  array{0: float, 1: float}  $d
     */
    private static function segmentsIntersect(array $a, array $b, array $c, array $d): bool
    {
        $o1 = self::orientation($a, $b, $c);
        $o2 = self::orientation($a, $b, $d);
        $o3 = self::orientation($c, $d, $a);
        $o4 = self::orientation($c, $d, $b);

        if ($o1 !== $o2 && $o3 !== $o4) {
            return true;
        }

        return ($o1 === 0 && self::pointOnSegment($c, $a, $b))
            || ($o2 === 0 && self::pointOnSegment($d, $a, $b))
            || ($o3 === 0 && self::pointOnSegment($a, $c, $d))
            || ($o4 === 0 && self::pointOnSegment($b, $c, $d));
    }

    /**
     * Orientation of ordered triplet (p, q, r): 0 = collinear, 1 = clockwise, 2 = counter-clockwise.
     *
     * @param  array{0: float, 1: float}  $p
     * @param  array{0: float, 1: float}  $q
     * @param  array{0: float, 1: float}  $r
     */
    private static function orientation(array $p, array $q, array $r): int
    {
        $val = ($q[0] - $p[0]) * ($r[1] - $q[1]) - ($q[1] - $p[1]) * ($r[0] - $q[0]);

        if (abs($val) <= self::EPSILON) {
            return 0;
        }

        return $val > 0 ? 1 : 2;
    }

    /**
     * Parameter u in [0, 1] where segment AB intersects segment CD, or null if parallel / non-intersecting.
     *
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     * @param  array{0: float, 1: float}  $c
     * @param  array{0: float, 1: float}  $d
     */
    private static function segmentIntersectionParameter(array $a, array $b, array $c, array $d): ?float
    {
        $rx = $b[1] - $a[1];
        $ry = $b[0] - $a[0];
        $sx = $d[1] - $c[1];
        $sy = $d[0] - $c[0];

        $denom = ($rx * $sy) - ($ry * $sx);
        if (abs($denom) < self::EPSILON) {
            return null;
        }

        $qpx = $c[1] - $a[1];
        $qpy = $c[0] - $a[0];

        $u = (($qpx * $sy) - ($qpy * $sx)) / $denom;
        $v = (($qpx * $ry) - ($qpy * $rx)) / $denom;

        if ($u >= -1e-9 && $u <= 1.0 + 1e-9 && $v >= -1e-9 && $v <= 1.0 + 1e-9) {
            return max(0.0, min(1.0, $u));
        }

        return null;
    }
}
