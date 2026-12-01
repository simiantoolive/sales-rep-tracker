<?php

namespace Tests\Feature;

use App\Jobs\ProcessRepDay;
use App\Models\LocationPing;
use App\Models\SalesRep;
use App\Services\Tracking\RepDayProcessor;
use App\Services\Tracking\RepDayRevisions;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\AuthenticatesTrackingUsers;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class LocationIngestTest extends TestCase
{
    use AuthenticatesTrackingUsers;
    use RefreshDatabase;
    use StoresPings;

    private const TODAY = '2026-11-20';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse(self::TODAY.' 18:30', 'Asia/Colombo'));
    }

    public function test_a_batch_is_stored_for_the_authenticated_devices_rep(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);

        $response = $this->postJson(route('api.v1.locations.store'), [
            'pings' => [
                $this->ping(self::TODAY, '09:00:00', accuracy: 6),
                $this->ping(self::TODAY, '09:00:30', lat: 6.9272),
            ],
        ]);

        $response->assertCreated()->assertExactJson(['data' => [
            'received' => 2, 'stored' => 2, 'duplicates' => 0, 'conflicts' => 0, 'conflicting_indexes' => [],
        ]]);
        $this->assertDatabaseCount('location_pings', 2);
        $this->assertDatabaseHas('location_pings', ['sales_rep_id' => $salesRep->id, 'recorded_at' => '2026-11-20 03:30:00', 'accuracy_meters' => 6]);
        $this->assertSame(1, app(RepDayRevisions::class)->current($salesRep->id, self::TODAY));
    }

    public function test_the_client_cannot_choose_which_rep_the_pings_belong_to(): void
    {
        $salesRep = SalesRep::factory()->create();
        $otherRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);

        $this->postJson(route('api.v1.locations.store'), [
            'sales_rep_id' => $otherRep->id,
            'pings' => [$this->ping(self::TODAY, '09:00:00') + ['sales_rep_id' => $otherRep->id]],
        ])->assertCreated();

        $this->assertDatabaseHas('location_pings', ['sales_rep_id' => $salesRep->id]);
        $this->assertDatabaseMissing('location_pings', ['sales_rep_id' => $otherRep->id]);
    }

    public function test_resending_the_same_batch_is_idempotent(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);
        $payload = ['pings' => [$this->ping(self::TODAY, '09:00:00'), $this->ping(self::TODAY, '09:00:30')]];

        $this->postJson(route('api.v1.locations.store'), $payload)->assertCreated()->assertJsonPath('data.stored', 2);

        $this->postJson(route('api.v1.locations.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('data.stored', 0)
            ->assertJsonPath('data.duplicates', 2)
            ->assertJsonPath('data.conflicts', 0);

        $this->assertSame(2, LocationPing::query()->count());
        $this->assertSame(1, app(RepDayRevisions::class)->current($salesRep->id, self::TODAY));
    }

    public function test_identical_pings_inside_one_batch_are_stored_once(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);

        $this->postJson(route('api.v1.locations.store'), ['pings' => [$this->ping(self::TODAY, '09:00:00'), $this->ping(self::TODAY, '09:00:00')]])
            ->assertCreated()
            ->assertJsonPath('data.stored', 1)
            ->assertJsonPath('data.duplicates', 1);
    }

    public function test_a_resend_with_different_coordinates_for_a_stored_second_is_reported_as_a_conflict(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);
        $this->postJson(route('api.v1.locations.store'), ['pings' => [$this->ping(self::TODAY, '09:00:00', lat: 6.9271)]])->assertCreated();

        $this->postJson(route('api.v1.locations.store'), ['pings' => [
            $this->ping(self::TODAY, '09:00:00', lat: 6.9999),
            $this->ping(self::TODAY, '09:00:30'),
        ]])
            ->assertCreated()
            ->assertJsonPath('data.stored', 1)
            ->assertJsonPath('data.duplicates', 0)
            ->assertJsonPath('data.conflicts', 1)
            ->assertJsonPath('data.conflicting_indexes', [0]);

        $this->assertDatabaseHas('location_pings', ['recorded_at' => '2026-11-20 03:30:00', 'latitude' => 6.9271]);
    }

    public function test_contradictory_pings_inside_one_batch_reject_the_whole_batch(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);

        $this->postJson(route('api.v1.locations.store'), ['pings' => [
            $this->ping(self::TODAY, '09:00:00', lat: 6.9271),
            $this->ping(self::TODAY, '09:00:30'),
            $this->ping(self::TODAY, '09:00:00', lat: 6.9300),
        ]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['pings.2.recorded_at' => 'The pings.2.recorded_at field has the same second as pings.0 but different coordinates.']);

        $this->assertDatabaseCount('location_pings', 0);
    }

    public function test_todays_processed_summary_is_updated_by_later_uploads(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);
        $firstStop = array_map(fn (array $point): array => $this->pointToPing($point), $this->stationary($this->localTimestamp(self::TODAY, 9), 20, 6.9271, 79.8612));
        $this->postJson(route('api.v1.locations.store'), ['pings' => $firstStop])->assertCreated();
        $this->artisan('tracking:process-day', ['date' => self::TODAY])->assertSuccessful();

        $this->actingAsDeviceOf($salesRep);
        $secondStop = array_map(fn (array $point): array => $this->pointToPing($point), $this->stationary($this->localTimestamp(self::TODAY, 11), 20, 6.9400, 79.8700));
        $this->postJson(route('api.v1.locations.store'), ['pings' => $secondStop])->assertCreated();

        $this->actingAsReportsManager($salesRep);
        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::TODAY]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.ping_count', count($firstStop) + count($secondStop))
            ->assertJsonPath('data.1.arrived_at', '2026-11-20T11:00:00+05:30');
    }

    public function test_a_batch_spanning_several_processed_days_invalidates_and_rebuilds_each_day(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $salesRep = SalesRep::factory()->create();
        $processor = app(RepDayProcessor::class);
        $processor->process($salesRep->id, TrackingDay::parse('2026-11-18'));
        $processor->process($salesRep->id, TrackingDay::parse('2026-11-19'));
        $this->actingAsDeviceOf($salesRep);

        $this->postJson(route('api.v1.locations.store'), ['pings' => [
            $this->ping('2026-11-18', '10:00:00'),
            $this->ping('2026-11-19', '10:00:00'),
            $this->ping('2026-11-19', '10:00:30'),
        ]])->assertCreated()->assertJsonPath('data.stored', 3);

        $revisions = app(RepDayRevisions::class);
        $this->assertNull($revisions->freshSummary($salesRep->id, '2026-11-18'));
        $this->assertNull($revisions->freshSummary($salesRep->id, '2026-11-19'));
        Queue::assertPushed(ProcessRepDay::class, 2);

        foreach (['2026-11-18' => 1, '2026-11-19' => 2] as $date => $expectedPings) {
            (new ProcessRepDay($salesRep->id, $date))->handle($processor, $revisions);
            $this->assertSame($expectedPings, $revisions->freshSummary($salesRep->id, $date)?->ping_count);
        }
    }

    public function test_a_failure_part_way_through_a_batch_stores_nothing_and_a_retry_stores_everything(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Uses a SQLite trigger to inject a write failure in the second insert chunk.');
        }

        Queue::fake([ProcessRepDay::class]);
        Exceptions::fake();
        $salesRep = SalesRep::factory()->create();
        $pastDay = TrackingDay::parse('2026-11-19');
        app(RepDayProcessor::class)->process($salesRep->id, $pastDay);
        $this->actingAsDeviceOf($salesRep);
        $pings = [];

        for ($index = 0; $index < 600; $index++) {
            $pings[] = $this->pointToPing(['lat' => $index === 550 ? 1.234567 : 6.9271, 'lng' => 79.8612, 'at' => $this->localTimestamp('2026-11-19', 9) + $index * 30]);
        }

        DB::statement("CREATE TRIGGER fail_second_chunk BEFORE INSERT ON location_pings WHEN NEW.latitude = 1.234567 BEGIN SELECT RAISE(ABORT, 'disk full'); END;");

        $this->postJson(route('api.v1.locations.store'), ['pings' => $pings])->assertServerError();

        $this->assertDatabaseCount('location_pings', 0);
        $this->assertSame(0, app(RepDayRevisions::class)->current($salesRep->id, '2026-11-19'));
        Queue::assertNothingPushed();

        DB::statement('DROP TRIGGER fail_second_chunk');

        $this->postJson(route('api.v1.locations.store'), ['pings' => $pings])
            ->assertCreated()
            ->assertJsonPath('data.stored', 600);

        $this->assertNull(app(RepDayRevisions::class)->freshSummary($salesRep->id, '2026-11-19'));
        Queue::assertPushed(ProcessRepDay::class, fn (ProcessRepDay $job): bool => $job->date === '2026-11-19');
    }

    public function test_a_failed_rebuild_dispatch_keeps_the_upload_and_is_requested_again_on_retry(): void
    {
        Exceptions::fake();
        $salesRep = SalesRep::factory()->create();
        app(RepDayProcessor::class)->process($salesRep->id, TrackingDay::parse('2026-11-19'));
        Bus::shouldReceive('dispatch')->twice()->andThrow(new RuntimeException('queue unavailable'));
        $this->actingAsDeviceOf($salesRep);
        $payload = ['pings' => [$this->ping('2026-11-19', '10:00:00')]];

        $this->postJson(route('api.v1.locations.store'), $payload)->assertCreated()->assertJsonPath('data.stored', 1);
        $this->postJson(route('api.v1.locations.store'), $payload)->assertCreated()->assertJsonPath('data.duplicates', 1);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'queue unavailable');
        $this->assertDatabaseCount('location_pings', 1);
        $this->assertNull(app(RepDayRevisions::class)->freshSummary($salesRep->id, '2026-11-19'));

        $this->actingAsReportsManager($salesRep);
        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '2026-11-19']))
            ->assertOk()
            ->assertJsonPath('meta.source', 'live')
            ->assertJsonPath('meta.ping_count', 1);
    }

    public function test_uploads_for_today_without_a_summary_queue_nothing(): void
    {
        Queue::fake([ProcessRepDay::class]);
        $this->actingAsDeviceOf(SalesRep::factory()->create());

        $this->postJson(route('api.v1.locations.store'), ['pings' => [$this->ping(self::TODAY, '09:00:00')]])->assertCreated();

        Queue::assertNotPushed(ProcessRepDay::class);
    }

    public function test_invalid_pings_are_rejected(): void
    {
        $this->actingAsDeviceOf(SalesRep::factory()->create());

        $this->postJson(route('api.v1.locations.store'), [
            'pings' => [
                ['latitude' => 120, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T10:00:00+05:30'],
                ['latitude' => 6.9, 'longitude' => 79.8, 'recorded_at' => '2026-11-21T10:00:00+05:30'],
                ['latitude' => 6.9, 'longitude' => 79.8],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['pings.0.latitude', 'pings.1.recorded_at', 'pings.2.recorded_at']);

        $this->postJson(route('api.v1.locations.store'), ['pings' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pings');

        $this->assertDatabaseCount('location_pings', 0);
    }

    /**
     * @return array{latitude: float, longitude: float, recorded_at: string, accuracy_meters?: float}
     */
    private function ping(string $date, string $localTime, float $lat = 6.9271, float $lng = 79.8612, ?float $accuracy = null): array
    {
        $ping = [
            'latitude' => $lat,
            'longitude' => $lng,
            'recorded_at' => CarbonImmutable::parse("{$date} {$localTime}", 'Asia/Colombo')->toIso8601String(),
        ];

        return $accuracy === null ? $ping : $ping + ['accuracy_meters' => $accuracy];
    }

    /**
     * @param  array{lat: float, lng: float, at: int}  $point
     * @return array{latitude: float, longitude: float, recorded_at: string}
     */
    private function pointToPing(array $point): array
    {
        return [
            'latitude' => round($point['lat'], 6),
            'longitude' => round($point['lng'], 6),
            'recorded_at' => TrackingDay::localTime($point['at'])->toIso8601String(),
        ];
    }
}
