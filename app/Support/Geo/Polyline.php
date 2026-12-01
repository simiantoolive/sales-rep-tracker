<?php

namespace App\Support\Geo;

/**
 * Google Encoded Polyline Algorithm Format.
 *
 * Stores a track as a compact ASCII string of delta-encoded coordinates,
 * typically 4-6 bytes per point instead of ~40 bytes per database row.
 */
final class Polyline
{
    public const DEFAULT_PRECISION = 6;

    /**
     * @param  iterable<array{lat: float, lng: float}>  $points
     */
    public static function encode(iterable $points, int $precision = self::DEFAULT_PRECISION): string
    {
        $factor = 10 ** $precision;
        $encoded = '';
        $previousLat = 0;
        $previousLng = 0;

        foreach ($points as $point) {
            $lat = (int) round($point['lat'] * $factor);
            $lng = (int) round($point['lng'] * $factor);

            $encoded .= self::encodeValue($lat - $previousLat).self::encodeValue($lng - $previousLng);

            $previousLat = $lat;
            $previousLng = $lng;
        }

        return $encoded;
    }

    /**
     * @return list<array{lat: float, lng: float}>
     */
    public static function decode(string $encoded, int $precision = self::DEFAULT_PRECISION): array
    {
        $factor = 10 ** $precision;
        $length = strlen($encoded);
        $index = 0;
        $lat = 0;
        $lng = 0;
        $points = [];

        while ($index < $length) {
            $lat += self::decodeValue($encoded, $index);
            $lng += self::decodeValue($encoded, $index);

            $points[] = ['lat' => $lat / $factor, 'lng' => $lng / $factor];
        }

        return $points;
    }

    private static function encodeValue(int $value): string
    {
        $value = $value < 0 ? ~($value << 1) : ($value << 1);
        $chunk = '';

        while ($value >= 0x20) {
            $chunk .= chr((0x20 | ($value & 0x1F)) + 63);
            $value >>= 5;
        }

        return $chunk.chr($value + 63);
    }

    private static function decodeValue(string $encoded, int &$index): int
    {
        $result = 0;
        $shift = 0;

        do {
            $byte = ord($encoded[$index++]) - 63;
            $result |= ($byte & 0x1F) << $shift;
            $shift += 5;
        } while ($byte >= 0x20);

        return ($result & 1) ? ~($result >> 1) : ($result >> 1);
    }
}
