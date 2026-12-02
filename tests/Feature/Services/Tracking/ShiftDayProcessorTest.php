<?php

namespace Tests\Feature\Services\Tracking;

use App\Enums\SegmentType;
use App\Models\RepDayRevision;
use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\LocationIngestor;
use App\Services\Tracking\ShiftDayProcessor;
use App\Support\Geo\Polyline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShiftDayProcessorTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_null_and_does_not_invent_a_revision_when_none_exists(): void
    {
        $shift = Shift::factory()->create();

        $result = app(ShiftDayProcessor::class)->process($shift, '2026-12-01');

        $this->assertNull($result);
        $this->assertSame(0, RepDayRevision::query()->count());
        $this->assertSame(0, RepDaySummary::query()->count());
    }

    public function test_processes_readings_into_accurate_summary_stops_moves_and_polylines(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'),
        ]);

        // 10 min walk -> 20 min stop (qualifying >= 15 min) -> 10 min walk.
        $readings = [];
        $t = CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC');

        for ($i = 0; $i < 20; $i++) {
            $readings[] = $this->reading($t->addSeconds($i * 30), 12.9700 + $i * 0.0002, 77.5900);
        }
        for ($i = 20; $i <= 60; $i++) {
            $readings[] = $this->reading($t->addSeconds($i * 30), 12.9740 + sin($i) * 0.00004, 77.5900 + cos($i) * 0.00004);
        }
        for ($i = 61; $i <= 80; $i++) {
            $readings[] = $this->reading($t->addSeconds($i * 30), 12.9740 + ($i - 60) * 0.0002, 77.5900);
        }

        app(LocationIngestor::class)->ingest($rep, $shift, $readings);

        $processor = app(ShiftDayProcessor::class);
        $summary = $processor->process($shift, '2026-12-01');

        $this->assertNotNull($summary);
        $this->assertFalse($summary->is_stale);
        $this->assertSame(1, $summary->source_revision);
        $this->assertSame(count($readings), $summary->ping_count);
        $this->assertGreaterThan(500.0, $summary->distance_meters);
        $this->assertNotEmpty(Polyline::decode((string) $summary->track_polyline));

        $segments = $summary->repDaySegments()->get();
        $this->assertCount(3, $segments);
        $this->assertSame([SegmentType::Move, SegmentType::Stop, SegmentType::Move], $segments->pluck('type')->all());
        $this->assertSame(count($readings), (int) $segments->sum('point_count'));
        $this->assertGreaterThanOrEqual(900, $segments[1]->duration_seconds);
        $this->assertSame(0.0, $segments[1]->distance_meters);
        $this->assertNull($segments[1]->path_polyline);
        $this->assertNotEmpty(Polyline::decode((string) $segments[0]->path_polyline));

        // Regression check: adjacent segments share exact boundaries with no missing time intervals.
        $this->assertTrue($segments[0]->ended_at->equalTo($segments[1]->started_at));
        $this->assertTrue($segments[1]->ended_at->equalTo($segments[2]->started_at));
        $this->assertSame(
            (int) $summary->first_ping_at->diffInSeconds($summary->last_ping_at),
            (int) $segments->sum('duration_seconds'),
        );

        // Safe to retry: no duplicate summaries or segments.
        $processor->process($shift, '2026-12-01', force: true);
        $this->assertSame(1, RepDaySummary::query()->count());
        $this->assertSame(3, RepDaySegment::query()->count());
    }

    public function test_concurrent_upload_during_processing_leaves_summary_stale_for_rebuild(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 11:00:00', 'UTC'),
        ]);

        $ingestor = app(LocationIngestor::class);
        $ingestor->ingest($rep, $shift, [
            $this->reading(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'), 12.9700, 77.5900),
            $this->reading(CarbonImmutable::parse('2026-12-01 09:01:00', 'UTC'), 12.9710, 77.5900),
        ]);

        $processor = app(ShiftDayProcessor::class);

        // Simulate a new upload committing AFTER readings were loaded, BEFORE summary is written.
        $firstSummary = $processor->process($shift, '2026-12-01', beforeSaveHook: function () use ($ingestor, $rep, $shift): void {
            $ingestor->ingest($rep, $shift, [
                $this->reading(CarbonImmutable::parse('2026-12-01 09:02:00', 'UTC'), 12.9720, 77.5900),
            ]);
        });

        $this->assertNotNull($firstSummary);
        $this->assertSame(1, $firstSummary->source_revision);
        $this->assertSame(2, $firstSummary->ping_count);
        $this->assertTrue($firstSummary->is_stale);

        // A follow-up run processes revision 2 and marks the summary fresh.
        $rebuilt = $processor->process($shift, '2026-12-01');
        $this->assertSame(2, $rebuilt->source_revision);
        $this->assertSame(3, $rebuilt->ping_count);
        $this->assertFalse($rebuilt->is_stale);
    }

    /**
     * @return array{reading_id: string, latitude: float, longitude: float, recorded_at: CarbonImmutable, accuracy_meters: float, speed_mps: float}
     */
    private function reading(CarbonImmutable $recordedAt, float $lat, float $lng): array
    {
        return [
            'reading_id' => (string) Str::uuid(),
            'latitude' => $lat,
            'longitude' => $lng,
            'recorded_at' => $recordedAt,
            'accuracy_meters' => 8.0,
            'speed_mps' => 1.0,
        ];
    }
}
