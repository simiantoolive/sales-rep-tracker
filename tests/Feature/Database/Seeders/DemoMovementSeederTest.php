<?php

namespace Tests\Feature\Database\Seeders;

use App\Enums\SegmentType;
use App\Enums\UserRole;
use App\Models\LocationPing;
use App\Models\RepDayRevision;
use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoMovementSeeder;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DemoMovementSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_seeds_shifts_pings_revisions_summaries_and_segments_consistently(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->seed(DemoUserSeeder::class);

        $reps = User::query()->where('role', UserRole::Rep)->orderBy('id')->get();
        $originalHashes = $reps->pluck('password', 'id')->all();

        $this->seed(DemoMovementSeeder::class);

        // Existing accounts and passwords are untouched.
        foreach ($reps as $rep) {
            $rep->refresh();
            $this->assertSame($originalHashes[$rep->id], $rep->password);
            $this->assertTrue(Hash::check(DemoUserSeeder::DEMO_PASSWORD, $rep->password));
            $this->assertSame(3, $rep->shifts()->count());
            $this->assertSame(0, $rep->shifts()->active()->count());
            $this->assertSame(3, $rep->repDayRevisions()->count());
            $this->assertSame(3, $rep->repDaySummaries()->count());
        }

        // 3 hours at 30-second intervals = 361 readings per shift, 6 shifts = 2,166 readings.
        $this->assertSame(6, Shift::query()->count());
        $this->assertSame(2166, LocationPing::query()->count());
        $this->assertSame(6, RepDayRevision::query()->count());
        $this->assertSame(6, RepDaySummary::query()->count());
        $this->assertSame(42, RepDaySegment::query()->count());

        // Verify internal consistency between pings, revision, summary, and segments for every shift.
        foreach (Shift::with(['repDaySummaries.repDaySegments', 'repDayRevisions'])->get() as $shift) {
            $pings = $shift->locationPings()->orderBy('recorded_at')->get();
            $revision = $shift->repDayRevisions->sole();
            $summary = $shift->repDaySummaries->sole();
            $segments = $summary->repDaySegments;

            $this->assertCount(361, $pings);
            $this->assertSame(30.0, $pings[0]->recorded_at->diffInSeconds($pings[1]->recorded_at));
            $this->assertNotNull($pings[0]->accuracy_meters);
            $this->assertNotNull($pings[0]->speed_mps);
            $this->assertGreaterThan($pings[0]->recorded_at, $pings[0]->received_at);

            $this->assertSame(1, $revision->revision);
            $this->assertSame($revision->revision, $summary->source_revision);
            $this->assertSame($revision->tracked_on->toDateString(), $summary->tracked_on->toDateString());
            $this->assertFalse($summary->is_stale);
            $this->assertNotNull($summary->processed_at);
            $this->assertNotEmpty($summary->track_polyline);
            $this->assertSame($pings->count(), $summary->ping_count);
            $this->assertTrue($summary->first_ping_at->equalTo($pings->first()->recorded_at));
            $this->assertTrue($summary->last_ping_at->equalTo($pings->last()->recorded_at));

            $this->assertCount(7, $segments);
            $this->assertSame([0, 1, 2, 3, 4, 5, 6], $segments->pluck('sequence')->all());
            $this->assertSame($summary->ping_count, (int) $segments->sum('point_count'));
            $this->assertEqualsWithDelta(
                $summary->distance_meters,
                (float) $segments->sum('distance_meters'),
                0.02,
            );
            $this->assertGreaterThan(0.0, $summary->distance_meters);

            foreach ($segments as $segment) {
                $this->assertSame(
                    (int) $segment->started_at->diffInSeconds($segment->ended_at),
                    $segment->duration_seconds,
                );

                if ($segment->type === SegmentType::Stop) {
                    $this->assertGreaterThanOrEqual(900, $segment->duration_seconds);
                    $this->assertNotNull($segment->latitude);
                    $this->assertNotNull($segment->longitude);
                    $this->assertSame(0.0, $segment->distance_meters);
                    $this->assertNull($segment->path_polyline);
                } else {
                    $this->assertNull($segment->latitude);
                    $this->assertNull($segment->longitude);
                    $this->assertGreaterThan(0.0, $segment->distance_meters);
                    $this->assertNotEmpty($segment->path_polyline);
                }
            }
        }
    }

    public function test_database_seeder_populates_all_tracking_tables_and_is_idempotent(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(3, User::query()->count());
        $this->assertSame(6, Shift::query()->count());
        $this->assertSame(2166, LocationPing::query()->count());
        $this->assertSame(6, RepDayRevision::query()->count());
        $this->assertSame(6, RepDaySummary::query()->count());
        $this->assertSame(42, RepDaySegment::query()->count());
    }

    public function test_both_reps_visit_the_shared_zone_at_different_times_and_durations(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->seed(DatabaseSeeder::class);

        $reps = User::query()->where('role', UserRole::Rep)->orderBy('id')->get();
        $targetDate = '2026-12-01';

        $visits = [];
        foreach ($reps as $rep) {
            $inside = $rep->locationPings()
                ->whereBetween('recorded_at', ["{$targetDate} 00:00:00+00", "{$targetDate} 23:59:59+00"])
                ->whereBetween('latitude', [12.973000, 12.978000])
                ->whereBetween('longitude', [77.593000, 77.598000])
                ->orderBy('recorded_at')
                ->get();

            $this->assertNotEmpty($inside);
            $visits[$rep->id] = [
                'first' => $inside->first()->recorded_at,
                'last' => $inside->last()->recorded_at,
                'duration_seconds' => $inside->first()->recorded_at->diffInSeconds($inside->last()->recorded_at),
            ];
        }

        $firstVisit = $visits[$reps[0]->id];
        $secondVisit = $visits[$reps[1]->id];

        $this->assertTrue($firstVisit['last']->lt($secondVisit['first']));
        $this->assertNotSame($firstVisit['duration_seconds'], $secondVisit['duration_seconds']);
        $this->assertGreaterThan(2000, $firstVisit['duration_seconds']);
        $this->assertGreaterThan(1500, $secondVisit['duration_seconds']);
    }

    public function test_uses_configured_business_timezone_and_stores_utc(): void
    {
        config(['tracking.business_timezone' => 'Asia/Kolkata']);
        $this->travelTo(CarbonImmutable::parse('2026-12-02 06:00:00', 'UTC'));
        $this->seed(DatabaseSeeder::class);

        $firstRep = User::query()->where('role', UserRole::Rep)->orderBy('id')->first();
        $firstShift = $firstRep->shifts()->orderBy('started_at')->first();

        // 09:00 Asia/Kolkata (UTC+05:30) is 03:30 UTC.
        $this->assertSame('2026-11-29T03:30:00Z', $firstShift->started_at->toIso8601ZuluString());
        $this->assertSame('2026-11-29T06:30:00Z', $firstShift->ended_at->toIso8601ZuluString());
        $this->assertSame('2026-11-29', $firstShift->repDaySummaries()->sole()->tracked_on->toDateString());
    }

    public function test_rerunning_preserves_existing_unrelated_shifts_and_modified_revisions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->seed(DemoUserSeeder::class);

        $firstRep = User::query()->where('role', UserRole::Rep)->orderBy('id')->first();
        $existingShift = Shift::factory()->for($firstRep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 19:35:42', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 19:35:43', 'UTC'),
        ]);

        $this->seed(DemoMovementSeeder::class);

        $revision = RepDayRevision::query()->orderBy('id')->firstOrFail();
        $revision->update(['revision' => 5]);

        $this->seed(DemoMovementSeeder::class);

        $this->assertTrue(Shift::query()->whereKey($existingShift->id)->exists());
        $this->assertSame(7, Shift::query()->count());
        $this->assertSame(2166, LocationPing::query()->count());
        $this->assertSame(6, RepDayRevision::query()->count());
        $this->assertSame(6, RepDaySummary::query()->count());
        $this->assertSame(42, RepDaySegment::query()->count());
        $this->assertSame(5, $revision->fresh()->revision);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blockedEnvironments(): array
    {
        return [
            'production' => ['production'],
            'staging' => ['staging'],
        ];
    }

    #[DataProvider('blockedEnvironments')]
    public function test_refuses_to_run_outside_local_and_testing(string $environment): void
    {
        $this->seed(DemoUserSeeder::class);
        $this->app->detectEnvironment(fn (): string => $environment);

        try {
            $this->app->make(DemoMovementSeeder::class)->setContainer($this->app)->__invoke();
            $this->fail('DemoMovementSeeder ran in '.$environment);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("[{$environment}]", $exception->getMessage());
        }

        $this->assertSame(0, Shift::query()->count());
        $this->assertSame(0, LocationPing::query()->count());
        $this->assertSame(0, RepDayRevision::query()->count());
        $this->assertSame(0, RepDaySummary::query()->count());
        $this->assertSame(0, RepDaySegment::query()->count());
    }

    #[DataProvider('blockedEnvironments')]
    public function test_database_seeder_skips_demo_data_outside_local_and_testing(string $environment): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->run();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Shift::query()->count());
        $this->assertSame(0, LocationPing::query()->count());
        $this->assertSame(0, RepDayRevision::query()->count());
        $this->assertSame(0, RepDaySummary::query()->count());
        $this->assertSame(0, RepDaySegment::query()->count());
    }

    public function test_throws_when_fewer_than_two_reps_exist(): void
    {
        User::factory()->create();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least two existing rep users');

        $this->app->make(DemoMovementSeeder::class)->setContainer($this->app)->__invoke();
    }
}
