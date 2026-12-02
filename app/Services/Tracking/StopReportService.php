<?php

namespace App\Services\Tracking;

use App\Enums\SegmentType;
use App\Models\RepDayRevision;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Produces the Stop Report for one representative on one business date across
 * all applicable shifts. Uses processed summaries only when their
 * `source_revision` is current and `is_stale` is false; otherwise calculates
 * live from raw `location_pings` via `ShiftDayAnalyzer`.
 */
class StopReportService
{
    public function __construct(
        private readonly ShiftDayAnalyzer $analyzer,
    ) {}

    /**
     * Build the stop report and route tracks for a rep on a business date (`Y-m-d`).
     *
     * @return array{
     *     rep: User,
     *     date: string,
     *     timezone: string,
     *     stops: list<array{
     *         shift_id: int,
     *         latitude: float,
     *         longitude: float,
     *         arrived_at: CarbonImmutable,
     *         departed_at: CarbonImmutable,
     *         duration_seconds: int,
     *         point_count: int
     *     }>,
     *     routes: list<array{
     *         shift_id: int,
     *         started_at: CarbonImmutable,
     *         ended_at: CarbonImmutable|null,
     *         track_polyline: string|null,
     *         ping_count: int,
     *         distance_meters: float,
     *         source: string
     *     }>
     * }
     */
    public function forRepOnDate(User $rep, string $date): array
    {
        $timezone = TrackingDay::businessTimezone();
        [$startUtc, $endExclusiveUtc] = TrackingDay::utcRangeForDate($date);
        $minDuration = (int) config('tracking.stops.min_duration_seconds', 900);

        $revisionShiftIds = RepDayRevision::query()
            ->where('user_id', $rep->id)
            ->where('tracked_on', $date)
            ->pluck('shift_id')
            ->all();

        $pingShiftIds = DB::table('location_pings')
            ->where('user_id', $rep->id)
            ->where('recorded_at', '>=', $startUtc->format('Y-m-d H:i:sP'))
            ->where('recorded_at', '<', $endExclusiveUtc->format('Y-m-d H:i:sP'))
            ->distinct()
            ->pluck('shift_id')
            ->all();

        $shiftIds = array_values(array_unique(array_merge($revisionShiftIds, $pingShiftIds)));

        if ($shiftIds === []) {
            return [
                'rep' => $rep,
                'date' => $date,
                'timezone' => $timezone,
                'stops' => [],
                'routes' => [],
            ];
        }

        $shifts = Shift::query()
            ->whereIn('id', $shiftIds)
            ->orderBy('started_at')
            ->orderBy('id')
            ->get();

        $revisions = RepDayRevision::query()
            ->whereIn('shift_id', $shiftIds)
            ->where('tracked_on', $date)
            ->get()
            ->keyBy('shift_id');

        $summaries = RepDaySummary::query()
            ->with('repDaySegments')
            ->whereIn('shift_id', $shiftIds)
            ->where('tracked_on', $date)
            ->get()
            ->keyBy('shift_id');

        $stops = [];
        $routes = [];

        foreach ($shifts as $shift) {
            /** @var RepDayRevision|null $revision */
            $revision = $revisions->get($shift->id);
            /** @var RepDaySummary|null $summary */
            $summary = $summaries->get($shift->id);

            $summaryIsCurrent = $summary !== null
                && ! $summary->is_stale
                && $revision !== null
                && $summary->source_revision >= $revision->revision;

            if ($summaryIsCurrent) {
                $routes[] = [
                    'shift_id' => $shift->id,
                    'started_at' => $shift->started_at,
                    'ended_at' => $shift->ended_at,
                    'track_polyline' => $summary->track_polyline,
                    'ping_count' => $summary->ping_count,
                    'distance_meters' => $summary->distance_meters,
                    'source' => 'summary',
                ];

                foreach ($summary->repDaySegments as $segment) {
                    if ($segment->type !== SegmentType::Stop || $segment->duration_seconds < $minDuration) {
                        continue;
                    }

                    $stops[] = [
                        'shift_id' => $shift->id,
                        'latitude' => (float) $segment->latitude,
                        'longitude' => (float) $segment->longitude,
                        'arrived_at' => $segment->started_at,
                        'departed_at' => $segment->ended_at,
                        'duration_seconds' => $segment->duration_seconds,
                        'point_count' => $segment->point_count,
                    ];
                }

                continue;
            }

            // Missing or stale summary: compute live from raw location_pings.
            $rawRows = DB::table('location_pings')
                ->where('shift_id', $shift->id)
                ->where('recorded_at', '>=', $startUtc->format('Y-m-d H:i:sP'))
                ->where('recorded_at', '<', $endExclusiveUtc->format('Y-m-d H:i:sP'))
                ->orderBy('recorded_at')
                ->orderBy('id')
                ->get(['latitude', 'longitude', 'recorded_at']);

            if ($rawRows->isEmpty()) {
                continue;
            }

            $points = [];
            foreach ($rawRows as $row) {
                $points[] = [
                    'lat' => (float) $row->latitude,
                    'lng' => (float) $row->longitude,
                    'recorded_at' => CarbonImmutable::parse((string) $row->recorded_at)->utc(),
                ];
            }

            $analysis = $this->analyzer->analyze($points);

            $routes[] = [
                'shift_id' => $shift->id,
                'started_at' => $shift->started_at,
                'ended_at' => $shift->ended_at,
                'track_polyline' => $analysis->trackPolyline,
                'ping_count' => $analysis->pingCount,
                'distance_meters' => $analysis->distanceMeters,
                'source' => 'live',
            ];

            foreach ($analysis->segments as $segment) {
                if ($segment['type'] !== SegmentType::Stop || $segment['duration_seconds'] < $minDuration) {
                    continue;
                }

                $stops[] = [
                    'shift_id' => $shift->id,
                    'latitude' => (float) $segment['latitude'],
                    'longitude' => (float) $segment['longitude'],
                    'arrived_at' => $segment['started_at'],
                    'departed_at' => $segment['ended_at'],
                    'duration_seconds' => $segment['duration_seconds'],
                    'point_count' => $segment['point_count'],
                ];
            }
        }

        usort(
            $stops,
            fn (array $a, array $b): int => $a['arrived_at']->getTimestamp() <=> $b['arrived_at']->getTimestamp(),
        );

        return [
            'rep' => $rep,
            'date' => $date,
            'timezone' => $timezone,
            'stops' => $stops,
            'routes' => $routes,
        ];
    }
}
