<?php

namespace Tests\Feature\Models;

use App\Models\LocationPing;
use App\Models\RepDayRevision;
use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RepDaySummaryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const UNIQUE_VIOLATION = '23505';

    private const FOREIGN_KEY_VIOLATION = '23503';

    private const CHECK_VIOLATION = '23514';

    public function test_persists_defaults_and_casts_every_field(): void
    {
        $shift = Shift::factory()->create();
        $summary = new RepDaySummary(['tracked_on' => '2026-12-01']);
        $summary->user_id = $shift->user_id;
        $summary->shift_id = $shift->id;
        $summary->save();

        $stored = RepDaySummary::query()->findOrFail($summary->id);

        $this->assertSame($shift->user_id, $stored->user_id);
        $this->assertSame($shift->id, $stored->shift_id);
        $this->assertInstanceOf(CarbonImmutable::class, $stored->tracked_on);
        $this->assertSame('2026-12-01', $stored->tracked_on->toDateString());
        $this->assertSame(0, $stored->ping_count);
        $this->assertSame(0.0, $stored->distance_meters);
        $this->assertNull($stored->first_ping_at);
        $this->assertNull($stored->last_ping_at);
        $this->assertNull($stored->track_polyline);
        $this->assertTrue($stored->is_stale);
        $this->assertSame(0, $stored->source_revision);
        $this->assertNull($stored->processed_at);
    }

    public function test_processed_timestamps_are_stored_in_utc(): void
    {
        $summary = RepDaySummary::factory()->processed(3)->create([
            'first_ping_at' => CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC'),
            'last_ping_at' => CarbonImmutable::parse('2026-12-01 16:30:15', 'UTC'),
            'processed_at' => CarbonImmutable::parse('2026-12-01 16:35:00', 'UTC'),
        ]);

        $stored = DB::table('rep_day_summaries')->where('id', $summary->id)->selectRaw(
            "to_char(first_ping_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') as first_ping,
             to_char(last_ping_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') as last_ping,
             to_char(processed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') as processed"
        )->first();

        $this->assertSame('2026-12-01 08:00:00', $stored->first_ping);
        $this->assertSame('2026-12-01 16:30:15', $stored->last_ping);
        $this->assertSame('2026-12-01 16:35:00', $stored->processed);
    }

    public function test_relationships_link_summaries_to_user_shift_and_ordered_segments(): void
    {
        $shift = Shift::factory()->create();
        $summary = RepDaySummary::factory()->for($shift)->create();
        RepDaySummary::factory()->create();

        $third = RepDaySegment::factory()->for($summary)->create(['sequence' => 2]);
        $first = RepDaySegment::factory()->for($summary)->create(['sequence' => 0]);
        $second = RepDaySegment::factory()->for($summary)->create(['sequence' => 1]);

        $this->assertTrue($summary->user->is($shift->user));
        $this->assertTrue($summary->shift->is($shift));
        $this->assertSame([$summary->id], $shift->repDaySummaries()->pluck('id')->all());
        $this->assertSame([$summary->id], $shift->user->repDaySummaries()->pluck('id')->all());
        $this->assertSame([$first->id, $second->id, $third->id], $summary->repDaySegments->pluck('id')->all());
    }

    public function test_factory_derives_the_user_from_the_shift(): void
    {
        $shift = Shift::factory()->create();

        $summary = RepDaySummary::factory()->for($shift)->create();
        $standalone = RepDaySummary::factory()->create();

        $this->assertSame($shift->user_id, $summary->user_id);
        $this->assertSame($standalone->shift->user_id, $standalone->user_id);
    }

    public function test_database_rejects_a_summary_whose_user_does_not_own_the_shift(): void
    {
        $shift = Shift::factory()->create();
        $otherRep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_summaries_shift_owner_foreign', fn () => $this->insertSummary([
            'user_id' => $otherRep->id,
            'shift_id' => $shift->id,
        ]));

        $this->assertSame(0, RepDaySummary::query()->count());
    }

    public function test_database_rejects_duplicate_summary_for_the_same_shift_and_date(): void
    {
        $summary = RepDaySummary::factory()->create(['tracked_on' => '2026-12-01']);

        $this->assertViolates(self::UNIQUE_VIOLATION, 'rep_day_summaries_shift_id_tracked_on_unique', fn () => $this->insertSummary([
            'user_id' => $summary->user_id,
            'shift_id' => $summary->shift_id,
            'tracked_on' => '2026-12-01',
        ]));
    }

    public function test_allows_multiple_shifts_on_the_same_date_for_one_user(): void
    {
        $rep = User::factory()->create();
        $morningShift = Shift::factory()->for($rep)->create();
        $eveningShift = Shift::factory()->for($rep)->create();

        RepDaySummary::factory()->for($morningShift)->create(['tracked_on' => '2026-12-01']);
        RepDaySummary::factory()->for($eveningShift)->create(['tracked_on' => '2026-12-01']);

        $this->assertSame(2, $rep->repDaySummaries()->where('tracked_on', '2026-12-01')->count());
    }

    public function test_allows_one_shift_crossing_midnight_to_have_summaries_on_two_dates(): void
    {
        $shift = Shift::factory()->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 22:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-02 04:00:00', 'UTC'),
        ]);

        RepDaySummary::factory()->for($shift)->create(['tracked_on' => '2026-12-01']);
        RepDaySummary::factory()->for($shift)->create(['tracked_on' => '2026-12-02']);

        $this->assertSame(2, $shift->repDaySummaries()->count());
    }

    /**
     * @return array<string, array{string, int|float, string}>
     */
    public static function negativeColumns(): array
    {
        return [
            'ping_count' => ['ping_count', -1, 'rep_day_summaries_ping_count_non_negative'],
            'distance_meters' => ['distance_meters', -0.01, 'rep_day_summaries_distance_non_negative'],
            'source_revision' => ['source_revision', -1, 'rep_day_summaries_source_revision_non_negative'],
        ];
    }

    #[DataProvider('negativeColumns')]
    public function test_rejects_negative_numeric_values(string $column, int|float $value, string $constraint): void
    {
        $shift = Shift::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, $constraint, fn () => $this->insertSummary([
            'user_id' => $shift->user_id,
            'shift_id' => $shift->id,
            $column => $value,
        ]));
    }

    public function test_rejects_last_ping_before_first_ping(): void
    {
        $shift = Shift::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, 'rep_day_summaries_ping_order', fn () => $this->insertSummary([
            'user_id' => $shift->user_id,
            'shift_id' => $shift->id,
            'first_ping_at' => CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'),
            'last_ping_at' => CarbonImmutable::parse('2026-12-01 11:59:59', 'UTC'),
        ]));
    }

    public function test_deleting_a_summary_cascades_segments_without_deleting_pings_or_revisions(): void
    {
        $shift = Shift::factory()->create();
        $ping = LocationPing::factory()->for($shift)->create();
        $revision = RepDayRevision::factory()->for($shift)->create(['tracked_on' => '2026-12-01', 'revision' => 2]);
        $summary = RepDaySummary::factory()->for($shift)->create(['tracked_on' => '2026-12-01']);
        $segment = RepDaySegment::factory()->for($summary)->create();

        $summary->delete();

        $this->assertDatabaseMissing('rep_day_summaries', ['id' => $summary->id]);
        $this->assertDatabaseMissing('rep_day_segments', ['id' => $segment->id]);
        $this->assertDatabaseHas('location_pings', ['id' => $ping->id]);
        $this->assertDatabaseHas('rep_day_revisions', ['id' => $revision->id]);
    }

    public function test_deleting_a_shift_or_user_with_summaries_is_restricted(): void
    {
        $summary = RepDaySummary::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_summaries_shift_owner_foreign', fn () => Shift::query()->whereKey($summary->shift_id)->delete());
        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, null, fn () => User::query()->whereKey($summary->user_id)->delete());

        $this->assertTrue(Shift::query()->whereKey($summary->shift_id)->exists());
        $this->assertTrue(User::query()->whereKey($summary->user_id)->exists());
    }

    public function test_reassigning_a_shift_with_summaries_to_another_user_is_restricted(): void
    {
        $summary = RepDaySummary::factory()->create();
        $otherRep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_summaries_shift_owner_foreign', fn () => Shift::query()->whereKey($summary->shift_id)->update(['user_id' => $otherRep->id]));

        $this->assertSame($summary->user_id, $summary->shift->fresh()->user_id);
    }

    public function test_user_and_shift_ids_cannot_be_mass_assigned(): void
    {
        $summary = new RepDaySummary(['user_id' => 1, 'shift_id' => 2, 'tracked_on' => '2026-12-01']);

        $this->assertNull($summary->user_id);
        $this->assertNull($summary->shift_id);
    }

    public function test_required_indexes_exist(): void
    {
        $indexes = collect(DB::select(
            "select indexname, indexdef from pg_indexes where tablename = 'rep_day_summaries'"
        ))->pluck('indexdef', 'indexname');

        $this->assertStringContainsString('UNIQUE INDEX', $indexes['rep_day_summaries_shift_id_tracked_on_unique']);
        $this->assertStringContainsString('(shift_id, tracked_on)', $indexes['rep_day_summaries_shift_id_tracked_on_unique']);
        $this->assertStringContainsString('(user_id, tracked_on)', $indexes['rep_day_summaries_user_id_tracked_on_index']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertSummary(array $overrides): void
    {
        DB::table('rep_day_summaries')->insert(array_merge([
            'tracked_on' => '2026-12-01',
            'ping_count' => 0,
            'distance_meters' => 0,
            'is_stale' => true,
            'source_revision' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    private function assertViolates(string $sqlState, ?string $constraint, callable $callback): void
    {
        try {
            DB::transaction($callback);
        } catch (QueryException $exception) {
            $this->assertSame($sqlState, (string) $exception->getCode(), $exception->getMessage());

            if ($constraint !== null) {
                $this->assertStringContainsString($constraint, $exception->getMessage());
            }

            return;
        }

        $this->fail("Expected SQLSTATE {$sqlState} but the statement succeeded.");
    }
}
