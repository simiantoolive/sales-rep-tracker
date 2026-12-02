<?php

namespace App\Support\Geo;

/**
 * Google Encoded Polyline Algorithm Format (precision 1e5).
 */
final class Polyline
{
    /**
     * Encode an ordered list of [lat, lng] coordinates into a polyline string.
     *
     * @param  list<array{0: float, 1: float}>  $points
     */
    public static function encode(array $points): string
    {
        $encoded = '';
        $prevLat = 0;
        $prevLng = 0;

        foreach ($points as [$lat, $lng]) {
            $currLat = (int) round($lat * 1e5);
            $currLng = (int) round($lng * 1e5);

            $encoded .= self::encodeSigned($currLat - $prevLat);
            $encoded .= self::encodeSigned($currLng - $prevLng);

            $prevLat = $currLat;
            $prevLng = $currLng;
        }

        return $encoded;
    }

    /**
     * Decode a polyline string back into a list of [lat, lng] coordinates.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function decode(string $encoded): array
    {
        $points = [];
        $index = 0;
        $length = strlen($encoded);
        $lat = 0;
        $lng = 0;

        while ($index < $length) {
            $lat += self::decodeSigned($encoded, $index);
            $lng += self::decodeSigned($encoded, $index);
            $points[] = [$lat / 1e5, $lng / 1e5];
        }

        return $points;
    }

    /**
     * Encode a single signed delta integer.
     */
    private static function encodeSigned(int $value): string
    {
        $v = $value < 0 ? ~($value << 1) : ($value << 1);
        $chunk = '';

        while ($v >= 0x20) {
            $chunk .= chr((0x20 | ($v & 0x1F)) + 63);
            $v >>= 5;
        }

        return $chunk.chr($v + 63);
    }

    /**
     * Decode a single signed delta integer starting at $index.
     */
    private static function decodeSigned(string $encoded, int &$index): int
    {
        $result = 0;
        $shift = 0;
        $length = strlen($encoded);

        do {
            if ($index >= $length) {
                break;
            }

            $byte = ord($encoded[$index++]) - 63;
            $result |= ($byte & 0x1F) << $shift;
            $shift += 5;
        } while ($byte >= 0x20);

        return ($result & 1) !== 0 ? ~($result >> 1) : ($result >> 1);
    }
}
