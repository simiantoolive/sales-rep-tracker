<?php

namespace App\Services\Tracking;

use App\Models\RepDayRevision;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Processes one shift on one business date into `rep_day_summaries` and
 * `rep_day_segments` using a revision-snapshot protocol so concurrent uploads
 * can never leave an outdated summary marked fresh.
 */
class ShiftDayProcessor
{
    public function __construct(
        private readonly ShiftDayAnalyzer $analyzer,
    ) {}

    /**
     * Process the given shift and business date (`Y-m-d`).
     *
     * Returns null if no revision record exists (revisions are created only
     * during ingestion, never invented by processing).
     *
     * @param  (callable(): void)|null  $beforeSaveHook  Optional hook invoked after reading pings and before the write transaction (used for deterministic concurrency tests).
     */
    public function process(
        Shift $shift,
        string $trackedOn,
        bool $force = false,
        ?callable $beforeSaveHook = null,
    ): ?RepDaySummary {
        // 1. Read the current revision BEFORE reading raw pings.
        $revisionRow = RepDayRevision::query()
            ->where('shift_id', $shift->id)
            ->where('tracked_on', $trackedOn)
            ->first();

        if ($revisionRow === null) {
            return null;
        }

        $snapshotRevision = $revisionRow->revision;

        // 2. Skip work when the summary is already fresh at this revision.
        if (! $force) {
            $existing = RepDaySummary::query()
                ->where('shift_id', $shift->id)
                ->where('tracked_on', $trackedOn)
                ->first();

            if ($existing !== null && ! $existing->is_stale && $existing->source_revision >= $snapshotRevision) {
                return $existing;
            }
        }

        // 3. Load raw pings for this shift and business date in chronological order.
        [$startUtc, $endExclusiveUtc] = TrackingDay::utcRangeForDate($trackedOn);

        $rawRows = DB::table('location_pings')
            ->where('shift_id', $shift->id)
            ->where('recorded_at', '>=', $startUtc->format('Y-m-d H:i:sP'))
            ->where('recorded_at', '<', $endExclusiveUtc->format('Y-m-d H:i:sP'))
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get(['latitude', 'longitude', 'recorded_at']);

        $points = [];
        foreach ($rawRows as $row) {
            $points[] = [
                'lat' => (float) $row->latitude,
                'lng' => (float) $row->longitude,
                'recorded_at' => CarbonImmutable::parse((string) $row->recorded_at)->utc(),
            ];
        }

        // 4. Compute stops, movement segments, distances, and polylines outside the write lock.
        $analysis = $this->analyzer->analyze($points);

        if ($beforeSaveHook !== null) {
            $beforeSaveHook();
        }

        // 5. Persist summary and segments transactionally, checking whether a newer
        //    upload incremented the revision while we were reading/analysing.
        return DB::transaction(function () use ($shift, $trackedOn, $snapshotRevision, $analysis): RepDaySummary {
            /** @var RepDayRevision $lockedRevision */
            $lockedRevision = RepDayRevision::query()
                ->where('shift_id', $shift->id)
                ->where('tracked_on', $trackedOn)
                ->lockForUpdate()
                ->firstOrFail();

            $summary = RepDaySummary::query()
                ->where('shift_id', $shift->id)
                ->where('tracked_on', $trackedOn)
                ->lockForUpdate()
                ->first();

            // Never let a slower, older job overwrite a summary built from a newer revision.
            if ($summary !== null && $summary->source_revision > $snapshotRevision) {
                return $summary;
            }

            $nowUtc = CarbonImmutable::now('UTC');
            $isStale = $lockedRevision->revision > $snapshotRevision;

            if ($summary === null) {
                $summary = new RepDaySummary;
                $summary->user_id = $shift->user_id;
                $summary->shift_id = $shift->id;
                $summary->tracked_on = $trackedOn;
            }

            $summary->fill([
                'ping_count' => $analysis->pingCount,
                'distance_meters' => $analysis->distanceMeters,
                'first_ping_at' => $analysis->firstPingAt,
                'last_ping_at' => $analysis->lastPingAt,
                'track_polyline' => $analysis->trackPolyline,
                'is_stale' => $isStale,
                'source_revision' => $snapshotRevision,
                'processed_at' => $nowUtc,
            ]);
            $summary->save();

            // Replace segments atomically inside the same transaction.
            $summary->repDaySegments()->delete();

            if ($analysis->segments !== []) {
                $timestamp = $nowUtc->format('Y-m-d H:i:sP');
                $segmentRows = [];

                foreach ($analysis->segments as $segment) {
                    $segmentRows[] = [
                        'rep_day_summary_id' => $summary->id,
                        'sequence' => $segment['sequence'],
                        'type' => $segment['type']->value,
                        'started_at' => $segment['started_at']->format('Y-m-d H:i:sP'),
                        'ended_at' => $segment['ended_at']->format('Y-m-d H:i:sP'),
                        'duration_seconds' => $segment['duration_seconds'],
                        'latitude' => $segment['latitude'] !== null ? number_format($segment['latitude'], 6, '.', '') : null,
                        'longitude' => $segment['longitude'] !== null ? number_format($segment['longitude'], 6, '.', '') : null,
                        'distance_meters' => number_format($segment['distance_meters'], 2, '.', ''),
                        'point_count' => $segment['point_count'],
                        'path_polyline' => $segment['path_polyline'],
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ];
                }

                DB::table('rep_day_segments')->insert($segmentRows);
            }

            return $summary;
        });
    }
}
