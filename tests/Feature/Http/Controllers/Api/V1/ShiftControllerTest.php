<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShiftControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function shiftRoutes(): array
    {
        return [
            'start' => ['api.v1.shifts.start'],
            'end' => ['api.v1.shifts.end'],
        ];
    }

    #[DataProvider('shiftRoutes')]
    public function test_returns_401_when_no_token_is_provided(string $routeName): void
    {
        $this->postJson(route($routeName))->assertUnauthorized();

        $this->assertSame(0, Shift::query()->count());
    }

    #[DataProvider('shiftRoutes')]
    public function test_returns_401_for_an_invalid_token(string $routeName): void
    {
        $this->withToken('1|not-a-real-token')->postJson(route($routeName))->assertUnauthorized();
    }

    #[DataProvider('shiftRoutes')]
    public function test_returns_403_for_an_admin(string $routeName): void
    {
        $admin = User::factory()->admin()->create();
        Shift::factory()->for($admin)->active()->create();
        Sanctum::actingAs($admin);

        $this->postJson(route($routeName))->assertForbidden();

        $this->assertSame(1, Shift::query()->count());
        $this->assertTrue($admin->activeShift()->exists());
    }

    public function test_start_creates_an_active_shift_at_server_time_and_returns_201(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:15:30', 'UTC'));
        $rep = User::factory()->create();
        Sanctum::actingAs($rep);

        $response = $this->postJson(route('api.v1.shifts.start'));

        $shift = Shift::query()->sole();
        $response->assertCreated()->assertExactJson(['data' => [
            'id' => $shift->id,
            'user_id' => $rep->id,
            'started_at' => '2026-12-01T10:15:30Z',
            'ended_at' => null,
            'is_active' => true,
        ]]);
        $this->assertTrue($shift->user->is($rep));
        $this->assertNull($shift->ended_at);
    }

    public function test_start_stores_the_timestamp_in_utc(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 23:45:00', 'UTC'));
        Sanctum::actingAs(User::factory()->create());

        $this->postJson(route('api.v1.shifts.start'))->assertCreated();

        $storedUtc = DB::table('shifts')
            ->selectRaw("to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') as utc")
            ->value('utc');
        $this->assertSame('2026-12-01 23:45:00', $storedUtc);
    }

    public function test_start_ignores_a_client_supplied_user_or_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'));
        $rep = User::factory()->create();
        $otherRep = User::factory()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.start'), [
            'user_id' => $otherRep->id,
            'started_at' => '2020-01-01T00:00:00Z',
        ])->assertCreated()
            ->assertJsonPath('data.user_id', $rep->id)
            ->assertJsonPath('data.started_at', '2026-12-01T09:00:00Z');

        $this->assertFalse($otherRep->shifts()->exists());
    }

    public function test_start_returns_409_when_the_rep_already_has_an_active_shift(): void
    {
        $rep = User::factory()->create();
        $active = Shift::factory()->for($rep)->active()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.start'))
            ->assertConflict()
            ->assertExactJson(['message' => 'You already have an active shift.']);

        $this->assertSame([$active->id], $rep->shifts()->pluck('id')->all());
    }

    public function test_second_start_in_a_row_returns_409_and_keeps_one_active_shift(): void
    {
        $rep = User::factory()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.start'))->assertCreated();
        $this->postJson(route('api.v1.shifts.start'))->assertConflict();

        $this->assertSame(1, $rep->shifts()->active()->count());
    }

    public function test_start_is_allowed_again_after_the_previous_shift_ended(): void
    {
        $rep = User::factory()->create();
        Shift::factory()->for($rep)->count(2)->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.start'))->assertCreated();

        $this->assertSame(3, $rep->shifts()->count());
        $this->assertSame(1, $rep->shifts()->active()->count());
    }

    public function test_another_reps_active_shift_does_not_block_starting(): void
    {
        $otherRep = User::factory()->create();
        Shift::factory()->for($otherRep)->active()->create();
        $rep = User::factory()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.start'))
            ->assertCreated()
            ->assertJsonPath('data.user_id', $rep->id);
    }

    public function test_end_sets_ended_at_to_server_time_and_returns_200(): void
    {
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC'),
            'ended_at' => null,
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 17:30:05', 'UTC'));
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.end'))
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $shift->id,
                'user_id' => $rep->id,
                'started_at' => '2026-12-01T08:00:00Z',
                'ended_at' => '2026-12-01T17:30:05Z',
                'is_active' => false,
            ]]);

        $this->assertSame('2026-12-01T17:30:05Z', $shift->fresh()->ended_at->toIso8601ZuluString());
    }

    public function test_end_returns_409_when_there_is_no_active_shift(): void
    {
        $rep = User::factory()->create();
        $finished = Shift::factory()->for($rep)->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.end'))
            ->assertConflict()
            ->assertExactJson(['message' => 'You do not have an active shift.']);

        $this->assertEquals($finished->ended_at, $finished->fresh()->ended_at);
    }

    public function test_second_end_in_a_row_returns_409(): void
    {
        $rep = User::factory()->create();
        Shift::factory()->for($rep)->active()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.end'))->assertOk();
        $this->postJson(route('api.v1.shifts.end'))->assertConflict();
    }

    public function test_end_never_touches_another_reps_active_shift(): void
    {
        $otherRep = User::factory()->create();
        $othersShift = Shift::factory()->for($otherRep)->active()->create();
        $rep = User::factory()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.end'), ['shift_id' => $othersShift->id])
            ->assertConflict();

        $this->assertNull($othersShift->fresh()->ended_at);
    }

    public function test_end_closes_only_the_callers_shift_when_both_reps_are_active(): void
    {
        $otherRep = User::factory()->create();
        $othersShift = Shift::factory()->for($otherRep)->active()->create();
        $rep = User::factory()->create();
        $ownShift = Shift::factory()->for($rep)->active()->create();
        Sanctum::actingAs($rep);

        $this->postJson(route('api.v1.shifts.end'))
            ->assertOk()
            ->assertJsonPath('data.id', $ownShift->id);

        $this->assertNotNull($ownShift->fresh()->ended_at);
        $this->assertNull($othersShift->fresh()->ended_at);
    }

    public function test_full_cycle_with_a_real_token(): void
    {
        $rep = User::factory()->create();
        $token = $rep->createToken('phone')->plainTextToken;

        $this->withToken($token)->postJson(route('api.v1.shifts.start'))->assertCreated();
        $this->withToken($token)->postJson(route('api.v1.shifts.end'))->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertSame(0, $rep->shifts()->active()->count());
        $this->assertSame(1, $rep->shifts()->count());
    }
}
