<?php

namespace App\Enums;

/**
 * Segment classification within a processed shift-day summary.
 */
enum SegmentType: string
{
    case Stop = 'stop';
    case Move = 'move';

    /**
     * Get every backing value.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
