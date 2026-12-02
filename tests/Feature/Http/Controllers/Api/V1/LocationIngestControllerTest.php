<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\LocationPing;
use App\Models\RepDayRevision;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocationIngestControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_when_unauthenticated(): void
    {
        $shift = Shift::factory()->active()->create();

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$this->readingPayload($shift->started_at->addMinute())],
        ])->assertUnauthorized();
    }

    public function test_returns_403_for_an_admin_user(): void
    {
        $admin = User::factory()->admin()->create();
        $shift = Shift::factory()->active()->create();
        Sanctum::actingAs($admin);

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$this->readingPayload($shift->started_at->addMinute())],
        ])->assertForbidden();
    }

    public function test_returns_403_when_rep_uploads_to_another_reps_shift(): void
    {
        $owner = User::factory()->create();
        $otherRep = User::factory()->create();
        $shift = Shift::factory()->for($owner)->active()->create();
        Sanctum::actingAs($otherRep);

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$this->readingPayload($shift->started_at->addMinute())],
        ])->assertForbidden();

        $this->assertSame(0, LocationPing::query()->count());
    }

    public function test_valid_batch_stores_pings_in_utc_increments_revision_and_marks_summary_stale(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:05:00', 'UTC'));
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => null,
        ]);
        $summary = RepDaySummary::factory()->for($shift)->processed(1)->create([
            'tracked_on' => '2026-12-01',
            'is_stale' => false,
        ]);
        RepDayRevision::factory()->for($shift)->create([
            'tracked_on' => '2026-12-01',
            'revision' => 1,
        ]);
        Sanctum::actingAs($rep);

        $readingId = (string) Str::uuid();
        $response = $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'user_id' => 9999, // Must be ignored; user comes from auth.
            'readings' => [
                [
                    'reading_id' => $readingId,
                    'latitude' => 12.971599,
                    'longitude' => 77.594566,
                    // Provide offset timezone (+05:30) and confirm UTC storage.
                    'recorded_at' => '2026-12-01T15:00:00+05:30',
                    'accuracy_meters' => 6.5,
                    'speed_mps' => 1.2,
                ],
            ],
        ]);

        $response->assertCreated()->assertExactJson([
            'data' => [
                'shift_id' => $shift->id,
                'received' => 1,
                'inserted' => 1,
                'duplicates' => 0,
            ],
        ]);

        $ping = LocationPing::query()->sole();
        $this->assertSame($rep->id, $ping->user_id);
        $this->assertSame($shift->id, $ping->shift_id);
        $this->assertSame($readingId, $ping->reading_id);
        $this->assertSame('2026-12-01T09:30:00Z', $ping->recorded_at->toIso8601ZuluString());
        $this->assertSame('2026-12-01T10:05:00Z', $ping->received_at->toIso8601ZuluString());

        $this->assertSame(2, $shift->repDayRevisions()->where('tracked_on', '2026-12-01')->value('revision'));
        $this->assertTrue($summary->fresh()->is_stale);
    }

    public function test_accepts_delayed_uploads_for_a_completed_shift_within_its_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00', 'UTC'));
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'),
        ]);
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [
                $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC')),
                $this->readingPayload(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC')),
            ],
        ])->assertCreated()
            ->assertJsonPath('data.inserted', 2)
            ->assertJsonPath('data.duplicates', 0);

        $this->assertSame(1, $shift->repDayRevisions()->where('tracked_on', '2026-12-01')->value('revision'));
    }

    public function test_rejects_readings_outside_shift_boundaries_or_in_the_future(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 11:00:00', 'UTC'));
        $rep = User::factory()->create();
        $completed = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'),
        ]);
        $active = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 10:30:00', 'UTC'),
            'ended_at' => null,
        ]);
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.locations.store', $completed), [
            'readings' => [$this->readingPayload(CarbonImmutable::parse('2026-12-01 08:59:59', 'UTC'))],
        ])->assertUnprocessable()->assertJsonValidationErrors(['readings.0.recorded_at']);

        $this->postJson(route('api.v1.shifts.locations.store', $completed), [
            'readings' => [$this->readingPayload(CarbonImmutable::parse('2026-12-01 10:00:01', 'UTC'))],
        ])->assertUnprocessable()->assertJsonValidationErrors(['readings.0.recorded_at']);

        $this->postJson(route('api.v1.shifts.locations.store', $active), [
            'readings' => [$this->readingPayload(CarbonImmutable::parse('2026-12-01 11:10:00', 'UTC'))],
        ])->assertUnprocessable()->assertJsonValidationErrors(['readings.0.recorded_at']);

        $this->assertSame(0, LocationPing::query()->count());
        $this->assertSame(0, RepDayRevision::query()->count());
    }

    public function test_rejects_invalid_coordinates_metrics_and_oversized_batches(): void
    {
        config(['tracking.ingest.max_batch_size' => 2]);
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'),
        ]);
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [
                [
                    'reading_id' => 'not-a-uuid',
                    'latitude' => 95.0,
                    'longitude' => -181.0,
                    'recorded_at' => '2026-12-01T10:00:00Z',
                    'accuracy_meters' => -1,
                    'speed_mps' => -0.5,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'readings.0.reading_id',
            'readings.0.latitude',
            'readings.0.longitude',
            'readings.0.accuracy_meters',
            'readings.0.speed_mps',
        ]);

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [
                $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:10:00', 'UTC')),
                $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:11:00', 'UTC')),
                $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:12:00', 'UTC')),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['readings']);
    }

    public function test_duplicate_only_retry_returns_200_and_does_not_increment_revision(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'),
        ]);
        Sanctum::actingAs($rep);

        $reading = $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:30:00', 'UTC'));

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$reading],
        ])->assertCreated();

        $summary = RepDaySummary::factory()->for($shift)->processed(1)->create([
            'tracked_on' => '2026-12-01',
            'is_stale' => false,
        ]);

        // Retry with identical reading (even repeated twice in the same payload).
        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$reading, $reading],
        ])->assertOk()->assertExactJson([
            'data' => [
                'shift_id' => $shift->id,
                'received' => 2,
                'inserted' => 0,
                'duplicates' => 2,
            ],
        ]);

        $this->assertSame(1, LocationPing::query()->count());
        $this->assertSame(1, $shift->repDayRevisions()->where('tracked_on', '2026-12-01')->value('revision'));
        $this->assertFalse($summary->fresh()->is_stale);
    }

    public function test_conflicting_reading_id_is_rejected_with_409_and_rolls_back_the_batch(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'),
        ]);
        Sanctum::actingAs($rep);

        $first = $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:30:00', 'UTC'));
        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$first],
        ])->assertCreated();

        // Reuse the same reading_id with different coordinates alongside a brand-new reading.
        $conflicting = array_merge($first, ['latitude' => 12.999999]);
        $brandNew = $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:31:00', 'UTC'));

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [$brandNew, $conflicting],
        ])->assertConflict()
            ->assertJsonPath('conflicting_reading_ids.0', $first['reading_id']);

        // Atomic rollback: the brand-new reading was not inserted and revision stayed 1.
        $this->assertSame(1, LocationPing::query()->count());
        $this->assertSame(1, $shift->repDayRevisions()->where('tracked_on', '2026-12-01')->value('revision'));
    }

    public function test_reusing_reading_id_under_another_shift_of_the_same_user_returns_409(): void
    {
        $rep = User::factory()->create();
        $firstShift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 11:00:00', 'UTC'),
        ]);
        $secondShift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 13:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 15:00:00', 'UTC'),
        ]);
        Sanctum::actingAs($rep);

        $reading = $this->readingPayload(CarbonImmutable::parse('2026-12-01 09:30:00', 'UTC'));
        $this->postJson(route('api.v1.shifts.locations.store', $firstShift), [
            'readings' => [$reading],
        ])->assertCreated();

        $reusedOnSecondShift = array_merge($reading, [
            'recorded_at' => CarbonImmutable::parse('2026-12-01 13:30:00', 'UTC')->toIso8601ZuluString(),
        ]);

        $this->postJson(route('api.v1.shifts.locations.store', $secondShift), [
            'readings' => [$reusedOnSecondShift],
        ])->assertConflict()
            ->assertJsonPath('conflicting_reading_ids.0', $reading['reading_id']);

        $this->assertSame(0, $secondShift->locationPings()->count());
        $this->assertSame(0, $secondShift->repDayRevisions()->count());
    }

    public function test_midnight_crossing_batch_increments_revisions_for_both_business_dates(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 23:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-02 02:00:00', 'UTC'),
        ]);
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.locations.store', $shift), [
            'readings' => [
                $this->readingPayload(CarbonImmutable::parse('2026-12-01 23:45:00', 'UTC')),
                $this->readingPayload(CarbonImmutable::parse('2026-12-02 00:15:00', 'UTC')),
            ],
        ])->assertCreated()->assertJsonPath('data.inserted', 2);

        $revisions = DB::table('rep_day_revisions')
            ->where('shift_id', $shift->id)
            ->orderBy('tracked_on')
            ->pluck('revision', 'tracked_on')
            ->all();

        $this->assertSame([
            '2026-12-01' => 1,
            '2026-12-02' => 1,
        ], $revisions);
    }

    /**
     * @return array{reading_id: string, latitude: float, longitude: float, recorded_at: string, accuracy_meters: float, speed_mps: float}
     */
    private function readingPayload(CarbonImmutable $recordedAt): array
    {
        return [
            'reading_id' => (string) Str::uuid(),
            'latitude' => 12.971599,
            'longitude' => 77.594566,
            'recorded_at' => $recordedAt->utc()->toIso8601ZuluString(),
            'accuracy_meters' => 8.0,
            'speed_mps' => 1.1,
        ];
    }
}
