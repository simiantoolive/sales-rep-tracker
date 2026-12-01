<?php

namespace Tests\Feature;

use App\Models\SalesRep;
use App\Models\User;
use App\Services\Tracking\RepDayProcessor;
use App\Support\TrackingDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AuthenticatesTrackingUsers;
use Tests\Concerns\StoresPings;
use Tests\TestCase;

class WorkingShiftTest extends TestCase
{
    use AuthenticatesTrackingUsers;
    use RefreshDatabase;
    use StoresPings;

    private const DATE = '2026-11-20';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Colombo'));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function shiftBoundaries(): array
    {
        return [
            'one second before start (local)' => ['2026-11-20T08:59:59+05:30', false],
            'exactly at start (local)' => ['2026-11-20T09:00:00+05:30', true],
            'last second of the shift (local)' => ['2026-11-20T16:59:59+05:30', true],
            'exactly at end (local)' => ['2026-11-20T17:00:00+05:30', false],
            'start expressed in UTC' => ['2026-11-20T03:30:00Z', true],
            'one second before start in UTC' => ['2026-11-20T03:29:59Z', false],
            'end expressed in UTC' => ['2026-11-20T11:30:00Z', false],
            'midday in another offset' => ['2026-11-20T08:00:00+02:00', true],
        ];
    }

    #[DataProvider('shiftBoundaries')]
    public function test_the_shift_is_inclusive_at_start_and_exclusive_at_end_in_the_business_timezone(string $recordedAt, bool $isAccepted): void
    {
        $this->actingAsDeviceOf(SalesRep::factory()->create());

        $response = $this->postJson(route('api.v1.locations.store'), ['pings' => [
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => $recordedAt],
        ]]);

        if ($isAccepted) {
            $response->assertCreated()->assertJsonPath('data.stored', 1);
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('pings.0.recorded_at');
            $this->assertDatabaseCount('location_pings', 0);
        }
    }

    public function test_a_ping_recorded_in_the_shift_is_accepted_when_uploaded_after_the_shift(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-21 08:15', 'Asia/Colombo'));
        $this->actingAsDeviceOf(SalesRep::factory()->create());

        $this->postJson(route('api.v1.locations.store'), ['pings' => [
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T16:45:00+05:30'],
        ]])->assertCreated()->assertJsonPath('data.stored', 1);
    }

    public function test_one_out_of_shift_ping_rejects_the_whole_batch_with_a_clear_message(): void
    {
        $this->actingAsDeviceOf(SalesRep::factory()->create());

        $response = $this->postJson(route('api.v1.locations.store'), ['pings' => [
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T16:59:00+05:30'],
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T17:00:05+05:30'],
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T10:00:00+05:30'],
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T07:30:00+05:30'],
        ]]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['pings.1.recorded_at', 'pings.3.recorded_at'])
            ->assertJsonMissingValidationErrors(['pings.0.recorded_at', 'pings.2.recorded_at']);
        $this->assertSame(
            'The pings.1.recorded_at (2026-11-20 17:00:05) is outside the working shift (09:00–17:00 Asia/Colombo). Out-of-shift locations are not accepted.',
            $response->json('errors')['pings.1.recorded_at'][0],
        );
        $this->assertDatabaseCount('location_pings', 0);
    }

    public function test_a_configured_shift_is_respected(): void
    {
        config(['tracking.shift.start' => '07:30', 'tracking.shift.end' => '12:00']);
        $this->actingAsDeviceOf(SalesRep::factory()->create());

        $this->postJson(route('api.v1.locations.store'), ['pings' => [
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T07:30:00+05:30'],
        ]])->assertCreated();

        $this->postJson(route('api.v1.locations.store'), ['pings' => [
            ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => '2026-11-20T12:00:00+05:30'],
        ]])->assertUnprocessable();
    }

    public function test_every_report_ignores_previously_stored_out_of_shift_pings(): void
    {
        $salesRep = SalesRep::factory()->create();
        $manager = User::factory()->manager()->create();
        $salesRep->update(['manager_id' => $manager->id]);
        // Stationary 08:00-09:30 and 16:40-17:40; only 09:00-09:30 and 16:40-16:59:30 are in the shift.
        $this->storePings($salesRep, [
            ...$this->stationary($this->localTimestamp(self::DATE, 8), 90, 6.9271, 79.8612),
            ...$this->stationary($this->localTimestamp(self::DATE, 16, 40), 60, 6.9400, 79.8700),
        ]);
        $inShiftPings = 61 + 40;

        $this->actingAs($manager)
            ->get(route('sales-reps.day', ['salesRep' => $salesRep, 'date' => self::DATE]))
            ->assertOk()
            ->assertSee('09:00 – 16:59', false)
            ->assertDontSee('08:00');

        $this->actingAsReportsManager($salesRep);
        $stops = $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => self::DATE]))
            ->assertOk()
            ->assertJsonPath('meta.ping_count', $inShiftPings)
            ->assertJsonPath('data.0.arrived_at', '2026-11-20T09:00:00+05:30')
            ->assertJsonPath('data.0.departed_at', '2026-11-20T09:30:00+05:30')
            ->assertJsonPath('data.1.departed_at', '2026-11-20T16:59:30+05:30');
        $this->assertCount(2, $stops->json('data'));

        $this->getJson(route('api.v1.zones.visits', ['date' => self::DATE, 'polygon' => '6.9261,79.8602;6.9261,79.8622;6.9281,79.8622;6.9281,79.8602']))
            ->assertOk()
            ->assertJsonPath('data.0.first_entered_at', '2026-11-20T09:00:00+05:30')
            ->assertJsonPath('data.0.pings_inside', 61);

        $summary = app(RepDayProcessor::class)->process($salesRep->id, TrackingDay::parse(self::DATE));
        $this->assertSame($inShiftPings, $summary->ping_count);
        $this->assertSame('2026-11-20 03:30:00', $summary->first_ping_at->utc()->format('Y-m-d H:i:s'));
    }
}
