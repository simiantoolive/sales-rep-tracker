<?php

namespace App\Services\Tracking;

use App\Enums\SegmentType;
use Carbon\CarbonImmutable;

/**
 * Calculated metrics and ordered segments for one shift on one business date.
 */
final readonly class ShiftDayAnalysis
{
    /**
     * @param  list<array{
     *     sequence: int,
     *     type: SegmentType,
     *     started_at: CarbonImmutable,
     *     ended_at: CarbonImmutable,
     *     duration_seconds: int,
     *     latitude: float|null,
     *     longitude: float|null,
     *     distance_meters: float,
     *     point_count: int,
     *     path_polyline: string|null
     * }>  $segments
     */
    public function __construct(
        public int $pingCount,
        public float $distanceMeters,
        public ?CarbonImmutable $firstPingAt,
        public ?CarbonImmutable $lastPingAt,
        public ?string $trackPolyline,
        public array $segments,
    ) {}
}
