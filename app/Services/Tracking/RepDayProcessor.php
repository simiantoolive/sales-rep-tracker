<?php

namespace App\Services\Tracking;

use App\Models\RepDaySummary;
use App\Support\Geo\Polyline;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Compresses one rep's raw day into a summary row, a handful of segments,
 * and encoded polylines. Safe to re-run: the previous result is replaced.
 */
final class RepDayProcessor
{
    public function __construct(
        private TrackLoader $trackLoader,
        private DayAnalyzer $dayAnalyzer,
    ) {}

    public function process(int $salesRepId, CarbonImmutable $day): RepDaySummary
    {
        $analysis = $this->dayAnalyzer->analyze(
            $this->trackLoader->forRepOnDay($salesRepId, $day),
            DayAnalysis::SOURCE_SUMMARY,
        );

        return DB::transaction(function () use ($salesRepId, $day, $analysis): RepDaySummary {
            RepDaySummary::query()
                ->where('sales_rep_id', $salesRepId)
                ->where('tracked_on', $day->toDateString())
                ->delete();

            $summary = RepDaySummary::query()->create([
                'sales_rep_id' => $salesRepId,
                'tracked_on' => $day->toDateString(),
                'ping_count' => $analysis->pingCount,
                'distance_meters' => $analysis->distanceMeters,
                'first_ping_at' => $this->toUtc($analysis->firstPingAt),
                'last_ping_at' => $this->toUtc($analysis->lastPingAt),
                'track_polyline' => Polyline::encode($analysis->track),
                'is_stale' => false,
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
    }

    private function toUtc(?int $timestamp): ?string
    {
        return $timestamp === null
            ? null
            : CarbonImmutable::createFromTimestamp($timestamp, 'UTC')->format(TrackingDay::STORAGE_FORMAT);
    }
}
