<?php

namespace Tests\Feature;

use App\Models\SalesRep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class SalesRepDayPageTest extends TestCase
{
    use RefreshDatabase;
    use StoresPings;

    public function test_index_lists_sales_reps(): void
    {
        $salesRep = SalesRep::factory()->create(['name' => 'Nimal Perera']);

        $this->get(route('sales-reps.index'))
            ->assertOk()
            ->assertSee('Nimal Perera')
            ->assertSee(route('sales-reps.day', ['salesRep' => $salesRep], false), false);
    }

    public function test_day_page_shows_the_timeline_and_map(): void
    {
        $salesRep = SalesRep::factory()->create(['name' => 'Nimal Perera']);
        $stop = $this->stationary($this->localTimestamp('2026-11-20', 9), 20, 6.9271, 79.8612);
        $walk = $this->walk(end($stop)['at'] + 30, 10, 6.9271, 79.8612);
        $this->storePings($salesRep, [...$stop, ...$walk]);

        $this->get(route('sales-reps.day', ['salesRep' => $salesRep, 'date' => '2026-11-20']))
            ->assertOk()
            ->assertSee('Nimal Perera')
            ->assertSee('09:00')
            ->assertSee('Stopped for')
            ->assertSee('Moving')
            ->assertSee('id="map"', false)
            ->assertSee('leaflet', false);
    }

    public function test_day_without_data_shows_an_empty_state(): void
    {
        $salesRep = SalesRep::factory()->create();

        $this->get(route('sales-reps.day', ['salesRep' => $salesRep, 'date' => '2026-11-20']))
            ->assertOk()
            ->assertSee('No location data recorded for this day.')
            ->assertDontSee('id="map"', false);
    }
}
