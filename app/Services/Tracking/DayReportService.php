<?php

namespace App\Services\Tracking;

use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use App\Models\SalesRep;
use App\Support\Geo\Polyline;
use Carbon\CarbonImmutable;

/**
 * Serves a rep's day from the processed summary when it is fresh, and falls
 * back to analysing raw pings for the current day or stale summaries.
 */
final class DayReportService
{
    public function __construct(
        private TrackLoader $trackLoader,
        private DayAnalyzer $dayAnalyzer,
    ) {}

    public function forDay(SalesRep $salesRep, CarbonImmutable $day): DayAnalysis
    {
        $summary = $salesRep->daySummaries()
            ->where('tracked_on', $day->toDateString())
            ->where('is_stale', false)
            ->with('segments')
            ->first();

        if ($summary !== null) {
            return $this->fromSummary($summary);
        }

        return $this->dayAnalyzer->analyze(
            $this->trackLoader->forRepOnDay($salesRep->id, $day),
            DayAnalysis::SOURCE_LIVE,
        );
    }

    private function fromSummary(RepDaySummary $summary): DayAnalysis
    {
        return new DayAnalysis(
            segments: $summary->segments->map(fn (RepDaySegment $segment): array => [
                'type' => $segment->type,
                'started_at' => $segment->started_at->getTimestamp(),
                'ended_at' => $segment->ended_at->getTimestamp(),
                'duration_seconds' => $segment->duration_seconds,
                'lat' => $segment->latitude,
                'lng' => $segment->longitude,
                'distance_meters' => $segment->distance_meters,
                'point_count' => $segment->point_count,
                'path' => $segment->path_polyline === null ? [] : Polyline::decode($segment->path_polyline),
            ])->all(),
            track: Polyline::decode($summary->track_polyline),
            pingCount: $summary->ping_count,
            distanceMeters: $summary->distance_meters,
            firstPingAt: $summary->first_ping_at?->getTimestamp(),
            lastPingAt: $summary->last_ping_at?->getTimestamp(),
            source: DayAnalysis::SOURCE_SUMMARY,
        );
    }
}
