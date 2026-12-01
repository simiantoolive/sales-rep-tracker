<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Converts business-timezone calendar days into UTC storage ranges.
 */
final class TrackingDay
{
    public const STORAGE_FORMAT = 'Y-m-d H:i:s';

    public static function timezone(): string
    {
        return config('tracking.timezone');
    }

    /**
     * Start of the given Y-m-d day in the business timezone.
     */
    public static function parse(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::timezone());
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay();
    }

    /**
     * Half-open UTC range [start, end) covering the business day, formatted for storage comparison.
     *
     * @return array{0: string, 1: string}
     */
    public static function utcRange(CarbonImmutable $day): array
    {
        $start = $day->setTimezone(self::timezone())->startOfDay();

        return [
            $start->utc()->format(self::STORAGE_FORMAT),
            $start->addDay()->utc()->format(self::STORAGE_FORMAT),
        ];
    }

    public static function localDateOf(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::timezone())->toDateString();
    }

    public static function localTime(int $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($timestamp, self::timezone());
    }
}
