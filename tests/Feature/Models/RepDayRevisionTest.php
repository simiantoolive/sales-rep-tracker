<?php

namespace Tests\Feature\Models;

use App\Models\RepDayRevision;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RepDayRevisionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const UNIQUE_VIOLATION = '23505';

    private const FOREIGN_KEY_VIOLATION = '23503';

    private const CHECK_VIOLATION = '23514';

    public function test_persists_defaults_and_casts(): void
    {
        $shift = Shift::factory()->create();
        $revision = new RepDayRevision(['tracked_on' => '2026-12-01']);
        $revision->user_id = $shift->user_id;
        $revision->shift_id = $shift->id;
        $revision->save();

        $stored = RepDayRevision::query()->findOrFail($revision->id);

        $this->assertSame($shift->user_id, $stored->user_id);
        $this->assertSame($shift->id, $stored->shift_id);
        $this->assertInstanceOf(CarbonImmutable::class, $stored->tracked_on);
        $this->assertSame('2026-12-01', $stored->tracked_on->toDateString());
        $this->assertSame(0, $stored->revision);
    }

    public function test_relationships_link_revisions_to_user_and_shift(): void
    {
        $shift = Shift::factory()->create();
        $revision = RepDayRevision::factory()->for($shift)->create();
        RepDayRevision::factory()->create();

        $this->assertTrue($revision->user->is($shift->user));
        $this->assertTrue($revision->shift->is($shift));
        $this->assertSame([$revision->id], $shift->repDayRevisions()->pluck('id')->all());
        $this->assertSame([$revision->id], $shift->user->repDayRevisions()->pluck('id')->all());
    }

    public function test_database_rejects_a_revision_whose_user_does_not_own_the_shift(): void
    {
        $shift = Shift::factory()->create();
        $otherRep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_revisions_shift_owner_foreign', fn () => $this->insertRevision([
            'user_id' => $otherRep->id,
            'shift_id' => $shift->id,
        ]));

        $this->assertSame(0, RepDayRevision::query()->count());
    }

    public function test_database_rejects_duplicate_revision_for_the_same_shift_and_date(): void
    {
        $revision = RepDayRevision::factory()->create(['tracked_on' => '2026-12-01']);

        $this->assertViolates(self::UNIQUE_VIOLATION, 'rep_day_revisions_shift_id_tracked_on_unique', fn () => $this->insertRevision([
            'user_id' => $revision->user_id,
            'shift_id' => $revision->shift_id,
            'tracked_on' => '2026-12-01',
        ]));
    }

    public function test_allows_multiple_shifts_on_the_same_date_and_midnight_crossing_shifts(): void
    {
        $rep = User::factory()->create();
        $morningShift = Shift::factory()->for($rep)->create();
        $nightShift = Shift::factory()->for($rep)->create();

        RepDayRevision::factory()->for($morningShift)->create(['tracked_on' => '2026-12-01']);
        RepDayRevision::factory()->for($nightShift)->create(['tracked_on' => '2026-12-01']);
        RepDayRevision::factory()->for($nightShift)->create(['tracked_on' => '2026-12-02']);

        $this->assertSame(2, $rep->repDayRevisions()->where('tracked_on', '2026-12-01')->count());
        $this->assertSame(2, $nightShift->repDayRevisions()->count());
    }

    public function test_database_rejects_negative_revision(): void
    {
        $shift = Shift::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, 'rep_day_revisions_revision_non_negative', fn () => $this->insertRevision([
            'user_id' => $shift->user_id,
            'shift_id' => $shift->id,
            'revision' => -1,
        ]));
    }

    public function test_deleting_a_shift_or_user_with_revisions_is_restricted(): void
    {
        $revision = RepDayRevision::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_revisions_shift_owner_foreign', fn () => Shift::query()->whereKey($revision->shift_id)->delete());
        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, null, fn () => User::query()->whereKey($revision->user_id)->delete());

        $this->assertTrue(Shift::query()->whereKey($revision->shift_id)->exists());
        $this->assertTrue(User::query()->whereKey($revision->user_id)->exists());
    }

    public function test_reassigning_a_shift_with_revisions_to_another_user_is_restricted(): void
    {
        $revision = RepDayRevision::factory()->create();
        $otherRep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_revisions_shift_owner_foreign', fn () => Shift::query()->whereKey($revision->shift_id)->update(['user_id' => $otherRep->id]));

        $this->assertSame($revision->user_id, $revision->shift->fresh()->user_id);
    }

    public function test_user_and_shift_ids_cannot_be_mass_assigned(): void
    {
        $revision = new RepDayRevision(['user_id' => 1, 'shift_id' => 2, 'tracked_on' => '2026-12-01']);

        $this->assertNull($revision->user_id);
        $this->assertNull($revision->shift_id);
    }

    public function test_required_indexes_exist(): void
    {
        $indexes = collect(DB::select(
            "select indexname, indexdef from pg_indexes where tablename = 'rep_day_revisions'"
        ))->pluck('indexdef', 'indexname');

        $this->assertStringContainsString('UNIQUE INDEX', $indexes['rep_day_revisions_shift_id_tracked_on_unique']);
        $this->assertStringContainsString('(shift_id, tracked_on)', $indexes['rep_day_revisions_shift_id_tracked_on_unique']);
        $this->assertStringContainsString('(user_id, tracked_on)', $indexes['rep_day_revisions_user_id_tracked_on_index']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertRevision(array $overrides): void
    {
        DB::table('rep_day_revisions')->insert(array_merge([
            'tracked_on' => '2026-12-01',
            'revision' => 0,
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
