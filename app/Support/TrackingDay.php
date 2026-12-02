<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Maps UTC timestamps to business-timezone calendar dates (`tracked_on`) and
 * converts business dates back to half-open UTC intervals [start, end).
 */
final class TrackingDay
{
    /**
     * Resolve the configured business timezone.
     */
    public static function businessTimezone(): string
    {
        return (string) config('tracking.business_timezone', config('app.timezone', 'UTC'));
    }

    /**
     * Determine the business calendar date (`Y-m-d`) for a timestamp.
     */
    public static function dateFor(CarbonImmutable $timestamp): string
    {
        return $timestamp->setTimezone(self::businessTimezone())->toDateString();
    }

    /**
     * Return the half-open UTC interval [startUtc, endExclusiveUtc) covering a business date.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function utcRangeForDate(string $dateString): array
    {
        $timezone = self::businessTimezone();
        $startLocal = CarbonImmutable::createFromFormat('!Y-m-d', $dateString, $timezone);
        $endLocal = $startLocal->addDay();

        return [$startLocal->utc(), $endLocal->utc()];
    }
}
