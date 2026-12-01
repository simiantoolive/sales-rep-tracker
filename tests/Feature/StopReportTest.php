<?php

namespace Tests\Feature;

use App\Models\SalesRep;
use App\Services\Tracking\RepDayProcessor;
use App\Support\TrackingDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesTrackingUsers;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class StopReportTest extends TestCase
{
    use AuthenticatesTrackingUsers;
    use RefreshDatabase;
    use StoresPings;

    private const DATE = '2026-11-20';

    public function test_it_returns_only_places_where_the_rep_stayed_fifteen_minutes_or_longer(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        $this->storeTypicalMorning($salesRep);

        $response = $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::DATE]));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.source', 'live')
            ->assertJsonPath('meta.criteria.radius_meters', 50)
            ->assertJsonPath('meta.criteria.min_duration_minutes', 15)
            ->assertJsonPath('data.0.arrived_at', TrackingDay::localTime($this->localTimestamp(self::DATE, 9))->toIso8601String())
            ->assertJsonStructure(['data' => [['latitude', 'longitude', 'arrived_at', 'departed_at', 'duration_seconds', 'duration_human', 'ping_count']]]);

        // The first walking ping is 40 m away, still inside the 50 m radius, so it extends the stop by one ping.
        $this->assertEqualsWithDelta(20 * 60, $response->json('data.0.duration_seconds'), 30);
        $this->assertGreaterThanOrEqual(25 * 60, $response->json('data.1.duration_seconds'));
    }

    public function test_it_serves_processed_days_from_the_summary(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        $this->storeTypicalMorning($salesRep);
        app(RepDayProcessor::class)->process($salesRep->id, TrackingDay::parse(self::DATE));

        $response = $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::DATE]));

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.source', 'summary');

        $this->assertEqualsWithDelta(20 * 60, $response->json('data.0.duration_seconds'), 30);
    }

    public function test_pings_from_other_days_and_other_reps_are_ignored(): void
    {
        $salesRep = SalesRep::factory()->create();
        $otherRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep, $otherRep);
        $this->storePings($salesRep, $this->stationary($this->localTimestamp('2026-11-19', 9), 30, 6.9271, 79.8612));
        $this->storePings($otherRep, $this->stationary($this->localTimestamp(self::DATE, 9), 30, 6.9271, 79.8612));

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::DATE]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_inaccurate_fixes_are_ignored_by_the_analysis(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 9), 30, 6.9271, 79.8612), accuracyMeters: 500);

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::DATE]))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.ping_count', 0);
    }

    public function test_the_report_only_uses_pings_recorded_inside_the_local_shift(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        // Stationary 08:30-09:20 Colombo time. Only 09:00-09:20 is in the shift (03:30 UTC onwards).
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 8, 30), 50, 6.9271, 79.8612));

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::DATE]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.arrived_at', '2026-11-20T09:00:00+05:30')
            ->assertJsonPath('data.0.duration_seconds', 20 * 60)
            ->assertJsonPath('meta.shift', '09:00–17:00 Asia/Colombo');
    }

    public function test_date_is_required_and_must_be_formatted(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '20/11/2026']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
    }

    public function test_unknown_rep_returns_not_found(): void
    {
        $this->actingAsReportsManager();

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => 999, 'date' => self::DATE]))
            ->assertNotFound();
    }

    /**
     * 20 min stop, 10 min walk, 8 min pause (not a stop), 10 min walk, 25 min stop.
     */
    private function storeTypicalMorning(SalesRep $salesRep): void
    {
        $start = $this->localTimestamp(self::DATE, 9);
        $firstStop = $this->stationary($start, 20, 6.9271, 79.8612);
        $walk = $this->walk(end($firstStop)['at'] + 30, 10, 6.9271, 79.8612);
        $pause = $this->stationary(end($walk)['at'] + 30, 8, end($walk)['lat'], end($walk)['lng']);
        $secondWalk = $this->walk(end($pause)['at'] + 30, 10, end($walk)['lat'], end($walk)['lng']);
        $lastStop = $this->stationary(end($secondWalk)['at'] + 30, 25, end($secondWalk)['lat'], end($secondWalk)['lng']);

        $this->storePings($salesRep, [...$firstStop, ...$walk, ...$pause, ...$secondWalk, ...$lastStop]);
    }
}
