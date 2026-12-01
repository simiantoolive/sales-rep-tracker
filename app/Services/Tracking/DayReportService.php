<?php

namespace App\Services\Tracking;

use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use App\Models\SalesRep;
use App\Support\Geo\Polyline;
use Carbon\CarbonImmutable;

/**
 * Serves a rep's day from the processed summary only while it matches the
 * day's current revision; otherwise (today, never processed, or outdated by a
 * later upload) the day is analysed from the raw shift pings.
 */
final class DayReportService
{
    public function __construct(
        private TrackLoader $trackLoader,
        private DayAnalyzer $dayAnalyzer,
        private RepDayRevisions $revisions,
    ) {}

    public function forDay(SalesRep $salesRep, CarbonImmutable $day): DayAnalysis
    {
        $summary = $this->revisions->freshSummary($salesRep->id, $day->toDateString());

        if ($summary !== null) {
            return $this->fromSummary($summary->load('segments'));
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
