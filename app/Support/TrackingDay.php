<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use LogicException;

/**
 * Converts business-timezone calendar days and working shifts into UTC storage ranges.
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
     * Local shift boundaries for a business day: [start, end).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function shiftBounds(CarbonImmutable $day): array
    {
        $localDay = $day->setTimezone(self::timezone())->startOfDay();
        $start = $localDay->setTimeFromTimeString(self::shiftTime('start'));
        $end = $localDay->setTimeFromTimeString(self::shiftTime('end'));

        if ($end <= $start) {
            throw new LogicException('The tracking shift end must be after its start; overnight shifts are not supported.');
        }

        return [$start, $end];
    }

    /**
     * Half-open UTC range [start, end) of the working shift, formatted for storage comparison.
     *
     * @return array{0: string, 1: string}
     */
    public static function shiftUtcRange(CarbonImmutable $day): array
    {
        [$start, $end] = self::shiftBounds($day);

        return [
            $start->utc()->format(self::STORAGE_FORMAT),
            $end->utc()->format(self::STORAGE_FORMAT),
        ];
    }

    /**
     * Whether a recorded moment (truncated to the second, as stored) falls inside its day's shift.
     */
    public static function isWithinShift(CarbonImmutable $recordedAt): bool
    {
        $local = $recordedAt->setTimezone(self::timezone())->startOfSecond();
        [$start, $end] = self::shiftBounds($local);

        return $local >= $start && $local < $end;
    }

    public static function shiftLabel(): string
    {
        return self::shiftTime('start').'–'.self::shiftTime('end').' '.self::timezone();
    }

    public static function localDateOf(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(self::timezone())->toDateString();
    }

    public static function localTime(int $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp($timestamp, self::timezone());
    }

    private static function shiftTime(string $boundary): string
    {
        $time = (string) config("tracking.shift.{$boundary}");

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            throw new LogicException("The tracking shift {$boundary} must be in HH:MM format.");
        }

        return $time;
    }
}
