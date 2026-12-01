<?php

namespace Tests\Feature;

use App\Models\SalesRep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class ZoneVisitTest extends TestCase
{
    use RefreshDatabase;
    use StoresPings;

    private const DATE = '2026-11-20';

    private const CENTER_LAT = 6.9271;

    private const CENTER_LNG = 79.8612;

    /** Roughly 220 m x 220 m square around the center. */
    private const ZONE = '6.9261,79.8602;6.9261,79.8622;6.9281,79.8622;6.9281,79.8602';

    public function test_it_lists_reps_who_entered_the_zone_with_time_spent_inside(): void
    {
        $visitor = SalesRep::factory()->create(['name' => 'Visitor']);
        $passerBy = SalesRep::factory()->create(['name' => 'Elsewhere']);
        $start = $this->localTimestamp(self::DATE, 10);

        $this->storePings($visitor, [
            ['lat' => 6.9300, 'lng' => 79.8612, 'at' => $start - 30],
            ...$this->stationary($start, 30, self::CENTER_LAT, self::CENTER_LNG),
            ['lat' => 6.9300, 'lng' => 79.8612, 'at' => $start + 30 * 60 + 30],
        ]);
        $this->storePings($passerBy, $this->stationary($start, 30, 6.9500, 79.8800));

        $response = $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]));

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sales_rep.name', 'Visitor')
            ->assertJsonPath('data.0.entries', 1)
            ->assertJsonPath('data.0.pings_inside', 61)
            // 30 min fully inside + half of each boundary-crossing interval.
            ->assertJsonPath('data.0.total_seconds', 30 * 60 + 15 + 15)
            ->assertJsonPath('meta.date', self::DATE)
            ->assertJsonCount(4, 'meta.polygon');
    }

    public function test_separate_entries_are_counted_and_summed(): void
    {
        $salesRep = SalesRep::factory()->create();
        $start = $this->localTimestamp(self::DATE, 10);

        $this->storePings($salesRep, [
            ...$this->stationary($start, 10, self::CENTER_LAT, self::CENTER_LNG),
            ['lat' => 6.9350, 'lng' => 79.8612, 'at' => $start + 10 * 60 + 30],
            ...$this->stationary($start + 11 * 60, 10, self::CENTER_LAT, self::CENTER_LNG),
        ]);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonPath('data.0.entries', 2)
            ->assertJsonPath('data.0.total_seconds', 10 * 60 + 15 + 15 + 10 * 60);
    }

    public function test_long_silent_gaps_are_capped(): void
    {
        config(['tracking.zone_max_gap_minutes' => 10]);
        $salesRep = SalesRep::factory()->create();
        $start = $this->localTimestamp(self::DATE, 10);

        $this->storePings($salesRep, [
            ['lat' => self::CENTER_LAT, 'lng' => self::CENTER_LNG, 'at' => $start],
            ['lat' => self::CENTER_LAT, 'lng' => self::CENTER_LNG, 'at' => $start + 2 * 3600],
        ]);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonPath('data.0.total_seconds', 10 * 60);
    }

    public function test_reps_are_sorted_by_time_inside(): void
    {
        $briefVisitor = SalesRep::factory()->create(['name' => 'Brief']);
        $longVisitor = SalesRep::factory()->create(['name' => 'Long']);
        $start = $this->localTimestamp(self::DATE, 10);

        $this->storePings($briefVisitor, $this->stationary($start, 5, self::CENTER_LAT, self::CENTER_LNG));
        $this->storePings($longVisitor, $this->stationary($start, 40, self::CENTER_LAT, self::CENTER_LNG));

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonPath('data.0.sales_rep.name', 'Long')
            ->assertJsonPath('data.1.sales_rep.name', 'Brief');
    }

    public function test_pings_on_other_days_are_ignored(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->storePings($salesRep, $this->stationary($this->localTimestamp('2026-11-21', 10), 30, self::CENTER_LAT, self::CENTER_LNG));

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_polygon_needs_at_least_three_valid_vertices(): void
    {
        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => '6.92,79.86;6.93,79.87']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vertices');

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => '6.92,79.86;95,79.87;6.93']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vertices.1.lat', 'vertices.2.lat']);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('polygon');
    }

    public function test_date_is_required(): void
    {
        $this->getJson(route('api.v1.zones.visits', ['polygon' => self::ZONE]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
    }
}
