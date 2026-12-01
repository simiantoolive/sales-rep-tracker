<?php

namespace App\Services\Tracking;

use App\Models\LocationPing;
use App\Models\SalesRep;
use App\Models\User;
use App\Support\Geo\GeoMath;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Config;

/**
 * Works out which of a manager's reps entered a polygon during the working
 * shift on a given day, and ESTIMATES how long they spent inside. GPS samples
 * are discrete, so time inside is an estimate, never an exact measurement.
 */
final class ZoneVisitCalculator
{
    public function __construct(
        private TrackLoader $trackLoader,
        #[Config('tracking.zone_max_gap_minutes')] private int $maxGapMinutes,
    ) {}

    /**
     * @param  list<array{lat: float, lng: float}>  $polygon
     * @return list<array{sales_rep: SalesRep, first_entered_at: int, last_seen_inside_at: int, entries: int, pings_inside: int, estimated_seconds_inside: int}>
     */
    public function visits(array $polygon, CarbonImmutable $day, User $manager): array
    {
        $visits = [];
        $candidateReps = SalesRep::query()
            ->managedBy($manager)
            ->whereIn('id', $this->candidateRepIds($polygon, $day, $manager))
            ->orderBy('name')
            ->get();

        foreach ($candidateReps as $salesRep) {
            $visit = $this->visitFor($this->trackLoader->forRepOnDay($salesRep->id, $day), $polygon);

            if ($visit !== null) {
                $visits[] = ['sales_rep' => $salesRep, ...$visit];
            }
        }

        usort($visits, fn (array $left, array $right): int => $right['estimated_seconds_inside'] <=> $left['estimated_seconds_inside']);

        return $visits;
    }

    /**
     * Time inside is accumulated between consecutive pings: fully when both
     * are inside, half when the pair crosses the boundary. Gaps are capped so
     * a silent device cannot inflate the total.
     *
     * @param  list<array{lat: float, lng: float, at: int}>  $points
     * @param  list<array{lat: float, lng: float}>  $polygon
     * @return array{first_entered_at: int, last_seen_inside_at: int, entries: int, pings_inside: int, estimated_seconds_inside: int}|null
     */
    public function visitFor(array $points, array $polygon): ?array
    {
        $maxGapSeconds = $this->maxGapMinutes * 60;
        $totalSeconds = 0.0;
        $entries = 0;
        $pingsInside = 0;
        $firstEnteredAt = null;
        $lastSeenInsideAt = null;
        $previousPoint = null;
        $wasInside = false;

        foreach ($points as $point) {
            $isInside = GeoMath::pointInPolygon($point['lat'], $point['lng'], $polygon);

            if ($previousPoint !== null) {
                $elapsed = min($point['at'] - $previousPoint['at'], $maxGapSeconds);

                if ($wasInside && $isInside) {
                    $totalSeconds += $elapsed;
                } elseif ($wasInside || $isInside) {
                    $totalSeconds += $elapsed / 2;
                }
            }

            if ($isInside) {
                $pingsInside++;
                $lastSeenInsideAt = $point['at'];

                if (! $wasInside) {
                    $entries++;
                    $firstEnteredAt ??= $point['at'];
                }
            }

            $previousPoint = $point;
            $wasInside = $isInside;
        }

        if ($entries === 0) {
            return null;
        }

        return [
            'first_entered_at' => $firstEnteredAt,
            'last_seen_inside_at' => $lastSeenInsideAt,
            'entries' => $entries,
            'pings_inside' => $pingsInside,
            'estimated_seconds_inside' => (int) round($totalSeconds),
        ];
    }

    /**
     * Cheap indexed bounding-box prefilter before the exact polygon test.
     *
     * @param  list<array{lat: float, lng: float}>  $polygon
     * @return list<int>
     */
    private function candidateRepIds(array $polygon, CarbonImmutable $day, User $manager): array
    {
        [$rangeStart, $rangeEnd] = TrackingDay::shiftUtcRange($day);
        $box = GeoMath::boundingBox($polygon);

        return LocationPing::query()
            ->where('recorded_at', '>=', $rangeStart)
            ->where('recorded_at', '<', $rangeEnd)
            ->whereIn('sales_rep_id', SalesRep::query()->managedBy($manager)->select('id'))
            ->whereBetween('latitude', [$box['min_lat'], $box['max_lat']])
            ->whereBetween('longitude', [$box['min_lng'], $box['max_lng']])
            ->distinct()
            ->pluck('sales_rep_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }
}
