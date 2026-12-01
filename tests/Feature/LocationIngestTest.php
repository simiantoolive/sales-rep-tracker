<?php

namespace Tests\Feature;

use App\Jobs\ProcessRepDay;
use App\Models\LocationPing;
use App\Models\RepDaySummary;
use App\Models\SalesRep;
use App\Support\TrackingDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LocationIngestTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_batch_of_pings_is_stored(): void
    {
        Queue::fake();
        $salesRep = SalesRep::factory()->create();
        $now = now()->toImmutable()->startOfMinute();

        $response = $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), [
            'pings' => [
                ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => $now->subMinute()->toIso8601String(), 'accuracy_meters' => 6],
                ['latitude' => 6.9272, 'longitude' => 79.8613, 'recorded_at' => $now->toIso8601String(), 'speed_mps' => 1.2],
            ],
        ]);

        $response->assertCreated()->assertExactJson(['data' => ['received' => 2, 'stored' => 2, 'duplicates' => 0]]);
        $this->assertDatabaseCount('location_pings', 2);
        $this->assertDatabaseHas('location_pings', [
            'sales_rep_id' => $salesRep->id,
            'recorded_at' => $now->utc()->format(TrackingDay::STORAGE_FORMAT),
        ]);
    }

    public function test_resending_the_same_batch_is_idempotent(): void
    {
        Queue::fake();
        $salesRep = SalesRep::factory()->create();
        $payload = ['pings' => [
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => now()->subMinutes(2)->toIso8601String()],
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => now()->subMinutes(2)->toIso8601String()],
        ]];

        $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), $payload)
            ->assertCreated()
            ->assertJsonPath('data.stored', 1)
            ->assertJsonPath('data.duplicates', 1);

        $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), $payload)
            ->assertCreated()
            ->assertJsonPath('data.stored', 0);

        $this->assertSame(1, LocationPing::query()->count());
    }

    public function test_late_pings_for_a_processed_day_mark_it_stale_and_queue_reprocessing(): void
    {
        Queue::fake();
        $salesRep = SalesRep::factory()->create();
        $pastDay = TrackingDay::today()->subDays(3);
        $summary = RepDaySummary::query()->create([
            'sales_rep_id' => $salesRep->id,
            'tracked_on' => $pastDay->toDateString(),
            'ping_count' => 0,
            'distance_meters' => 0,
            'track_polyline' => '',
            'processed_at' => now(),
        ]);

        $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), [
            'pings' => [['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => $pastDay->setTime(11, 0)->toIso8601String()]],
        ])->assertCreated();

        $this->assertTrue($summary->fresh()->is_stale);
        Queue::assertPushed(
            ProcessRepDay::class,
            fn (ProcessRepDay $job): bool => $job->salesRepId === $salesRep->id && $job->date === $pastDay->toDateString(),
        );
    }

    public function test_pings_for_today_do_not_queue_reprocessing(): void
    {
        Queue::fake();
        $salesRep = SalesRep::factory()->create();

        $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), [
            'pings' => [['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => now()->toIso8601String()]],
        ])->assertCreated();

        Queue::assertNothingPushed();
    }

    public function test_invalid_pings_are_rejected(): void
    {
        $salesRep = SalesRep::factory()->create();

        $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), [
            'pings' => [
                ['latitude' => 120, 'longitude' => 79.8612, 'recorded_at' => now()->toIso8601String()],
                ['latitude' => 6.9, 'longitude' => 79.8, 'recorded_at' => now()->addHour()->toIso8601String()],
                ['latitude' => 6.9, 'longitude' => 79.8],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['pings.0.latitude', 'pings.1.recorded_at', 'pings.2.recorded_at']);

        $this->postJson(route('api.v1.sales-reps.locations.store', $salesRep), ['pings' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pings');

        $this->assertDatabaseCount('location_pings', 0);
    }
}
