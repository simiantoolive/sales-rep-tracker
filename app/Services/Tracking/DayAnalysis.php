<?php

namespace App\Services\Tracking;

use App\Enums\SegmentType;

/**
 * The analysed shape of one rep's day: an ordered timeline of stops and moves
 * plus a simplified track for display.
 *
 * @phpstan-type Segment array{
 *     type: SegmentType,
 *     started_at: int,
 *     ended_at: int,
 *     duration_seconds: int,
 *     lat: float|null,
 *     lng: float|null,
 *     distance_meters: int,
 *     point_count: int,
 *     path: list<array{lat: float, lng: float}>
 * }
 */
final readonly class DayAnalysis
{
    public const SOURCE_SUMMARY = 'summary';

    public const SOURCE_LIVE = 'live';

    /**
     * @param  list<Segment>  $segments
     * @param  list<array{lat: float, lng: float}>  $track
     */
    public function __construct(
        public array $segments,
        public array $track,
        public int $pingCount,
        public int $distanceMeters,
        public ?int $firstPingAt,
        public ?int $lastPingAt,
        public string $source,
    ) {}

    /**
     * @return list<Segment>
     */
    public function stops(): array
    {
        return $this->segmentsOfType(SegmentType::Stop);
    }

    /**
     * @return list<Segment>
     */
    public function moves(): array
    {
        return $this->segmentsOfType(SegmentType::Move);
    }

    /**
     * @return list<Segment>
     */
    private function segmentsOfType(SegmentType $type): array
    {
        return array_values(array_filter(
            $this->segments,
            fn (array $segment): bool => $segment['type'] === $type,
        ));
    }
}
