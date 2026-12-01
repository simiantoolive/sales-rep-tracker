<?php

namespace App\Services\Tracking;

use App\Models\RepDaySummary;
use App\Support\Geo\Polyline;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Compresses one rep's working-shift pings into a summary row, a handful of
 * segments, and encoded polylines.
 *
 * Concurrency: the day's revision is read BEFORE the pings, and the summary
 * is stamped with it. An upload that commits after that read bumps the
 * revision, so the summary is treated as outdated and a follow-up rebuild is
 * queued. A slower run can never overwrite a summary built from a newer
 * revision. Safe to re-run.
 */
final class RepDayProcessor
{
    public function __construct(
        private TrackLoader $trackLoader,
        private DayAnalyzer $dayAnalyzer,
        private RepDayRevisions $revisions,
        private RepDayRebuildDispatcher $rebuildDispatcher,
    ) {}

    public function process(int $salesRepId, CarbonImmutable $day): RepDaySummary
    {
        $date = $day->toDateString();
        $revision = $this->revisions->current($salesRepId, $date);

        $analysis = $this->dayAnalyzer->analyze(
            $this->trackLoader->forRepOnDay($salesRepId, $day),
            DayAnalysis::SOURCE_SUMMARY,
        );

        $summary = DB::transaction(function () use ($salesRepId, $date, $analysis, $revision): RepDaySummary {
            $existing = RepDaySummary::query()
                ->where('sales_rep_id', $salesRepId)
                ->where('tracked_on', $date)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->source_revision > $revision) {
                return $existing;
            }

            $existing?->delete();

            $summary = RepDaySummary::query()->create([
                'sales_rep_id' => $salesRepId,
                'tracked_on' => $date,
                'ping_count' => $analysis->pingCount,
                'distance_meters' => $analysis->distanceMeters,
                'first_ping_at' => $this->toUtc($analysis->firstPingAt),
                'last_ping_at' => $this->toUtc($analysis->lastPingAt),
                'track_polyline' => Polyline::encode($analysis->track),
                'source_revision' => $revision,
                'processed_at' => now(),
            ]);

            $summary->segments()->createMany(array_map(fn (array $segment): array => [
                'type' => $segment['type'],
                'started_at' => $this->toUtc($segment['started_at']),
                'ended_at' => $this->toUtc($segment['ended_at']),
                'duration_seconds' => $segment['duration_seconds'],
                'latitude' => $segment['lat'],
                'longitude' => $segment['lng'],
                'distance_meters' => $segment['distance_meters'],
                'point_count' => $segment['point_count'],
                'path_polyline' => $segment['path'] === [] ? null : Polyline::encode($segment['path']),
            ], $analysis->segments));

            return $summary;
        });

        if ($this->revisions->current($salesRepId, $date) !== $summary->source_revision) {
            $this->rebuildDispatcher->dispatch($salesRepId, $date);
        }

        return $summary;
    }

    private function toUtc(?int $timestamp): ?string
    {
        return $timestamp === null
            ? null
            : CarbonImmutable::createFromTimestamp($timestamp, 'UTC')->format(TrackingDay::STORAGE_FORMAT);
    }
}
