<?php

namespace Tests\Feature\Models;

use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShiftTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_database_rejects_a_second_active_shift_for_the_same_user(): void
    {
        $rep = User::factory()->create();
        Shift::factory()->for($rep)->active()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('shifts')->insert([
            'user_id' => $rep->id,
            'started_at' => now(),
            'ended_at' => null,
        ]);
    }

    public function test_database_allows_many_ended_shifts_and_one_active_per_user(): void
    {
        $rep = User::factory()->create();
        Shift::factory()->for($rep)->count(3)->create();
        Shift::factory()->for($rep)->active()->create();
        Shift::factory()->active()->create();

        $this->assertSame(5, Shift::query()->count());
        $this->assertSame(2, Shift::query()->active()->count());
    }

    public function test_database_rejects_an_end_before_the_start(): void
    {
        $this->expectException(QueryException::class);

        Shift::factory()->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 09:59:59', 'UTC'),
        ]);
    }

    public function test_user_id_cannot_be_mass_assigned(): void
    {
        $shift = new Shift(['user_id' => 999, 'started_at' => now()]);

        $this->assertNull($shift->user_id);
    }

    public function test_user_relationships_return_all_shifts_and_the_active_one(): void
    {
        $rep = User::factory()->create();
        $ended = Shift::factory()->for($rep)->create();
        $active = Shift::factory()->for($rep)->active()->create();
        Shift::factory()->active()->create();

        $this->assertEqualsCanonicalizing([$ended->id, $active->id], $rep->shifts()->pluck('id')->all());
        $this->assertTrue($rep->activeShift->is($active));
        $this->assertTrue($active->user->is($rep));
    }
}
