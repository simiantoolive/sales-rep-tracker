<?php

namespace Tests\Feature;

use App\Models\SalesRep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesTrackingUsers;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class ZoneVisitTest extends TestCase
{
    use AuthenticatesTrackingUsers;
    use RefreshDatabase;
    use StoresPings;

    private const DATE = '2026-11-20';

    private const CENTER_LAT = 6.9271;

    private const CENTER_LNG = 79.8612;

    /** Roughly 220 m x 220 m square around the center. */
    private const ZONE = '6.9261,79.8602;6.9261,79.8622;6.9281,79.8622;6.9281,79.8602';

    public function test_it_lists_reps_who_entered_the_zone_with_estimated_time_inside(): void
    {
        $visitor = SalesRep::factory()->create(['name' => 'Visitor']);
        $passerBy = SalesRep::factory()->create(['name' => 'Elsewhere']);
        $this->actingAsReportsManager($visitor, $passerBy);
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
            ->assertJsonPath('data.0.estimated_seconds_inside', 30 * 60 + 15 + 15)
            ->assertJsonPath('meta.date', self::DATE)
            ->assertJsonPath('meta.max_gap_minutes', 10)
            ->assertJsonCount(4, 'meta.polygon');
        $this->assertStringContainsString('estimated', $response->json('meta.estimation'));
    }

    public function test_separate_entries_are_counted_and_summed(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        $start = $this->localTimestamp(self::DATE, 10);

        $this->storePings($salesRep, [
            ...$this->stationary($start, 10, self::CENTER_LAT, self::CENTER_LNG),
            ['lat' => 6.9350, 'lng' => 79.8612, 'at' => $start + 10 * 60 + 30],
            ...$this->stationary($start + 11 * 60, 10, self::CENTER_LAT, self::CENTER_LNG),
        ]);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonPath('data.0.entries', 2)
            ->assertJsonPath('data.0.estimated_seconds_inside', 10 * 60 + 15 + 15 + 10 * 60);
    }

    public function test_long_silent_gaps_are_capped(): void
    {
        config(['tracking.zone_max_gap_minutes' => 10]);
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        $start = $this->localTimestamp(self::DATE, 10);

        $this->storePings($salesRep, [
            ['lat' => self::CENTER_LAT, 'lng' => self::CENTER_LNG, 'at' => $start],
            ['lat' => self::CENTER_LAT, 'lng' => self::CENTER_LNG, 'at' => $start + 2 * 3600],
        ]);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonPath('data.0.estimated_seconds_inside', 10 * 60);
    }

    public function test_a_single_sample_inside_counts_as_an_entry_with_no_measurable_time(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);

        $this->storePings($salesRep, [['lat' => self::CENTER_LAT, 'lng' => self::CENTER_LNG, 'at' => $this->localTimestamp(self::DATE, 10)]]);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonPath('data.0.entries', 1)
            ->assertJsonPath('data.0.estimated_seconds_inside', 0);
    }

    public function test_reps_are_sorted_by_time_inside(): void
    {
        $briefVisitor = SalesRep::factory()->create(['name' => 'Brief']);
        $longVisitor = SalesRep::factory()->create(['name' => 'Long']);
        $this->actingAsReportsManager($briefVisitor, $longVisitor);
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
        $this->actingAsReportsManager($salesRep);
        $this->storePings($salesRep, $this->stationary($this->localTimestamp('2026-11-21', 10), 30, self::CENTER_LAT, self::CENTER_LNG));

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_reps_of_other_managers_are_never_listed(): void
    {
        $ownRep = SalesRep::factory()->create(['name' => 'Own']);
        $foreignRep = SalesRep::factory()->create(['name' => 'Foreign']);
        $this->actingAsReportsManager($ownRep);
        $start = $this->localTimestamp(self::DATE, 10);
        $this->storePings($ownRep, $this->stationary($start, 20, self::CENTER_LAT, self::CENTER_LNG));
        $this->storePings($foreignRep, $this->stationary($start, 20, self::CENTER_LAT, self::CENTER_LNG));

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sales_rep.name', 'Own');
    }

    public function test_an_explicitly_closed_polygon_is_accepted(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsReportsManager($salesRep);
        $this->storePings($salesRep, $this->stationary($this->localTimestamp(self::DATE, 10), 10, self::CENTER_LAT, self::CENTER_LNG));

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => self::ZONE.';6.9261,79.8602']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(4, 'meta.polygon');
    }

    public function test_polygon_needs_at_least_three_valid_vertices(): void
    {
        $this->actingAsReportsManager();

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => '6.92,79.86;6.93,79.87']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vertices' => 'The polygon must have at least 3 vertices.']);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => '6.92,79.86;95,79.87;6.93']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vertices.1.lat', 'vertices.2.lat']);

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('polygon');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function malformedPolygons(): array
    {
        return [
            'repeated vertex leaves two distinct points' => ['6.92,79.86;6.93,79.87;6.92,79.86', 'The polygon must have at least 3 distinct vertices.'],
            'collinear vertices' => ['6.92,79.86;6.93,79.86;6.94,79.86', 'The polygon must enclose an area; its vertices are collinear.'],
            'self-intersecting bow tie' => ['6.92,79.86;6.93,79.87;6.92,79.87;6.93,79.86', 'The polygon edges may not cross or touch each other.'],
            'spans the antimeridian' => ['6.0,-179.9;6.0,179.9;7.0,179.9;7.0,-179.9', 'The polygon may not span 180° of longitude or more (antimeridian zones are not supported).'],
        ];
    }

    #[DataProvider('malformedPolygons')]
    public function test_malformed_polygons_are_rejected(string $polygon, string $message): void
    {
        $this->actingAsReportsManager();

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => $polygon]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['polygon' => $message]);
    }

    public function test_oversized_polygon_input_is_rejected(): void
    {
        $this->actingAsReportsManager();

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => str_repeat('6.9271,79.8612;', 800)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['polygon' => 'The polygon field must not be greater than 10000 characters.']);
    }

    public function test_date_is_required_and_must_be_a_real_calendar_date(): void
    {
        $this->actingAsReportsManager();

        $this->getJson(route('api.v1.zones.visits', ['polygon' => self::ZONE]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');

        $this->getJson(route('api.v1.zones.visits', ['date' => '2026-02-30', 'polygon' => self::ZONE]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
    }
}
