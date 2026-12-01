<?php

namespace Tests\Feature;

use App\Enums\SegmentType;
use App\Models\RepDaySummary;
use App\Models\SalesRep;
use App\Services\Tracking\RepDayRevisions;
use App\Support\Geo\Polyline;
use App\Support\TrackingDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class ProcessTrackingDayTest extends TestCase
{
    use RefreshDatabase;
    use StoresPings;

    private const DATE = '2026-11-20';

    public function test_it_compresses_a_day_into_a_summary_with_segments(): void
    {
        $salesRep = SalesRep::factory()->create();
        $start = $this->localTimestamp(self::DATE, 9);
        $stop = $this->stationary($start, 20, 6.9271, 79.8612);
        $walk = $this->walk(end($stop)['at'] + 30, 30, 6.9271, 79.8612);
        $this->storePings($salesRep, [...$stop, ...$walk]);

        $this->artisan('tracking:process-day', ['date' => self::DATE])->assertSuccessful();

        $summary = RepDaySummary::query()->with('segments')->sole();
        $this->assertSame(self::DATE, $summary->tracked_on);
        $this->assertSame(count($stop) + count($walk), $summary->ping_count);
        $this->assertSame(0, $summary->source_revision);
        $this->assertNotNull(app(RepDayRevisions::class)->freshSummary($salesRep->id, self::DATE));
        $this->assertSame([SegmentType::Stop, SegmentType::Move], $summary->segments->pluck('type')->all());
        $this->assertLessThan(count($walk), count(Polyline::decode($summary->track_polyline)));
    }

    public function test_reprocessing_replaces_the_previous_result(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 9), 20, 6.9271, 79.8612));

        $this->artisan('tracking:process-day', ['date' => self::DATE])->assertSuccessful();
        $this->artisan('tracking:process-day', ['date' => self::DATE])->assertSuccessful();

        $this->assertDatabaseCount('rep_day_summaries', 1);
        $this->assertDatabaseCount('rep_day_segments', 1);
    }

    public function test_it_defaults_to_yesterday_and_skips_idle_reps(): void
    {
        $activeRep = SalesRep::factory()->create();
        SalesRep::factory()->create();
        $yesterday = TrackingDay::today()->subDay()->toDateString();
        $this->storePings($activeRep, $this->stationary($this->localTimestamp($yesterday, 9), 20, 6.9271, 79.8612));

        $this->artisan('tracking:process-day')->assertSuccessful();

        $this->assertDatabaseCount('rep_day_summaries', 1);
        $this->assertDatabaseHas('rep_day_summaries', ['sales_rep_id' => $activeRep->id, 'tracked_on' => $yesterday]);
    }

    public function test_it_rejects_a_malformed_date(): void
    {
        $this->artisan('tracking:process-day', ['date' => '20-11-2026'])->assertFailed();
    }
}
