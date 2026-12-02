<?php

namespace App\Services\Tracking;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Geo\GeoMath;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Calculates which representatives entered a geographic polygon on a business
 * date and their total estimated time inside it, directly from raw timestamped
 * `location_pings`.
 *
 * Assumptions:
 * - Boundary crossings: movement between consecutive readings is linearly
 *   interpolated; time inside is calculated from the exact segment/polygon
 *   intersection fraction.
 * - Gaps / missing readings: any gap exceeding `config('tracking.zones.max_gap_seconds')`
 *   (default 300 s) is excluded rather than assumed to be spent inside the zone.
 * - Candidate prefilter: uses indexed `(recorded_at)` + polygon bounding box to
 *   find candidate shifts, then loads the full shift-day ping sequence so
 *   neighbouring outside readings are retained for accurate entry/exit timing.
 * - No double-counting: intervals across repeated visits and multiple shifts
 *   for the same rep are merged before summing durations.
 */
class ZoneVisitCalculator
{
    /**
     * Calculate zone visits for all reps on `$date` (`Y-m-d`) within an open polygon ring.
     *
     * @param  list<array{0: float, 1: float}>  $polygonRing
     * @return list<array{
     *     user_id: int,
     *     name: string,
     *     email: string,
     *     total_seconds: int,
     *     visit_count: int,
     *     first_entered_at: CarbonImmutable,
     *     last_exited_at: CarbonImmutable
     * }>
     */
    public function calculate(string $date, array $polygonRing): array
    {
        [$startUtc, $endExclusiveUtc] = TrackingDay::utcRangeForDate($date);
        $bbox = GeoMath::boundingBox($polygonRing);
        $maxGapSeconds = (int) config('tracking.zones.max_gap_seconds', 300);

        $startStr = $startUtc->format('Y-m-d H:i:sP');
        $endStr = $endExclusiveUtc->format('Y-m-d H:i:sP');

        // 1. Prefilter candidate (user_id, shift_id) pairs using date + bounding box.
        $candidates = DB::table('location_pings as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('u.role', UserRole::Rep->value)
            ->where('p.recorded_at', '>=', $startStr)
            ->where('p.recorded_at', '<', $endStr)
            ->whereBetween('p.latitude', [$bbox['min_lat'], $bbox['max_lat']])
            ->whereBetween('p.longitude', [$bbox['min_lng'], $bbox['max_lng']])
            ->distinct()
            ->get(['p.user_id', 'p.shift_id']);

        if ($candidates->isEmpty()) {
            return [];
        }

        $candidateShiftIds = $candidates->pluck('shift_id')->unique()->values()->all();
        $candidateUserIds = $candidates->pluck('user_id')->unique()->values()->all();

        $users = User::query()
            ->whereIn('id', $candidateUserIds)
            ->get(['id', 'name', 'email'])
            ->keyBy('id');

        // 2. Load full chronologically ordered raw pings for each candidate shift on this date
        //    so outside boundary-neighbouring points are available for entry/exit interpolation.
        $pingsByShift = DB::table('location_pings')
            ->whereIn('shift_id', $candidateShiftIds)
            ->where('recorded_at', '>=', $startStr)
            ->where('recorded_at', '<', $endStr)
            ->orderBy('shift_id')
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get(['user_id', 'shift_id', 'latitude', 'longitude', 'recorded_at'])
            ->groupBy('shift_id');

        /** @var array<int, list<array{0: float, 1: float}>> $intervalsByUser */
        $intervalsByUser = [];

        foreach ($pingsByShift as $shiftPings) {
            $userId = (int) $shiftPings->first()->user_id;
            $points = [];

            foreach ($shiftPings as $row) {
                $points[] = [
                    'lat' => (float) $row->latitude,
                    'lng' => (float) $row->longitude,
                    'ts' => (float) CarbonImmutable::parse((string) $row->recorded_at)->utc()->getTimestamp(),
                ];
            }

            $count = count($points);

            // Handle isolated inside point(s) even when no valid adjacent interval bridges them.
            for ($i = 0; $i < $count; $i++) {
                if (GeoMath::pointInPolygon($points[$i]['lat'], $points[$i]['lng'], $polygonRing)) {
                    $intervalsByUser[$userId][] = [$points[$i]['ts'], $points[$i]['ts']];
                }
            }

            for ($i = 1; $i < $count; $i++) {
                $prev = $points[$i - 1];
                $curr = $points[$i];
                $dt = $curr['ts'] - $prev['ts'];

                if ($dt <= 0.0 || $dt > $maxGapSeconds) {
                    continue;
                }

                $insideFractions = GeoMath::segmentInsideIntervals(
                    [$prev['lat'], $prev['lng']],
                    [$curr['lat'], $curr['lng']],
                    $polygonRing,
                );

                foreach ($insideFractions as [$uStart, $uEnd]) {
                    $intervalsByUser[$userId][] = [
                        $prev['ts'] + ($uStart * $dt),
                        $prev['ts'] + ($uEnd * $dt),
                    ];
                }
            }
        }

        // 3. Merge overlapping/adjacent intervals per rep to avoid any double-counting.
        $results = [];

        foreach ($intervalsByUser as $userId => $rawIntervals) {
            /** @var User|null $user */
            $user = $users->get($userId);
            if ($user === null || $rawIntervals === []) {
                continue;
            }

            $merged = $this->mergeIntervals($rawIntervals);
            $totalSeconds = 0.0;

            foreach ($merged as [$startTs, $endTs]) {
                $totalSeconds += max(0.0, $endTs - $startTs);
            }

            $firstEntered = CarbonImmutable::createFromTimestamp((int) round($merged[0][0]), 'UTC');
            $lastExited = CarbonImmutable::createFromTimestamp((int) round($merged[count($merged) - 1][1]), 'UTC');

            $results[] = [
                'user_id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'total_seconds' => (int) round($totalSeconds),
                'visit_count' => count($merged),
                'first_entered_at' => $firstEntered,
                'last_exited_at' => $lastExited,
            ];
        }

        usort(
            $results,
            fn (array $a, array $b): int => ($b['total_seconds'] <=> $a['total_seconds'])
                ?: ($a['user_id'] <=> $b['user_id']),
        );

        return $results;
    }

    /**
     * Sort and merge overlapping or touching [start, end] intervals.
     *
     * @param  list<array{0: float, 1: float}>  $intervals
     * @return list<array{0: float, 1: float}>
     */
    private function mergeIntervals(array $intervals): array
    {
        usort($intervals, fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));

        $merged = [$intervals[0]];

        for ($i = 1, $count = count($intervals); $i < $count; $i++) {
            $current = $intervals[$i];
            $lastIndex = count($merged) - 1;

            if ($current[0] <= $merged[$lastIndex][1] + 1e-6) {
                $merged[$lastIndex][1] = max($merged[$lastIndex][1], $current[1]);
            } else {
                $merged[] = $current;
            }
        }

        return $merged;
    }
}
