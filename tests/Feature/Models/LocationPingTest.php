<?php

namespace Tests\Feature\Models;

use App\Models\LocationPing;
use App\Models\Shift;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocationPingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const UNIQUE_VIOLATION = '23505';

    private const FOREIGN_KEY_VIOLATION = '23503';

    private const CHECK_VIOLATION = '23514';

    public function test_persists_every_field_with_the_expected_types(): void
    {
        $shift = Shift::factory()->active()->create();
        $ping = new LocationPing([
            'reading_id' => '0b6f3c9e-6a8d-4e0a-9b51-2f1f4c3d7e10',
            'latitude' => 12.971599,
            'longitude' => 77.594566,
            'recorded_at' => CarbonImmutable::parse('2026-12-01 10:15:30', 'UTC'),
            'received_at' => CarbonImmutable::parse('2026-12-01 10:15:42', 'UTC'),
            'accuracy_meters' => 8.5,
            'speed_mps' => 1.45,
        ]);
        $ping->user_id = $shift->user_id;
        $ping->shift_id = $shift->id;
        $ping->save();

        $stored = LocationPing::query()->findOrFail($ping->id);

        $this->assertSame($shift->user_id, $stored->user_id);
        $this->assertSame($shift->id, $stored->shift_id);
        $this->assertSame('0b6f3c9e-6a8d-4e0a-9b51-2f1f4c3d7e10', $stored->reading_id);
        $this->assertSame(12.971599, $stored->latitude);
        $this->assertSame(77.594566, $stored->longitude);
        $this->assertSame(8.5, $stored->accuracy_meters);
        $this->assertSame(1.45, $stored->speed_mps);
        $this->assertInstanceOf(CarbonImmutable::class, $stored->recorded_at);
        $this->assertSame('2026-12-01T10:15:30Z', $stored->recorded_at->toIso8601ZuluString());
        $this->assertSame('2026-12-01T10:15:42Z', $stored->received_at->toIso8601ZuluString());
    }

    public function test_timestamps_are_stored_in_utc(): void
    {
        $ping = LocationPing::factory()->create([
            'recorded_at' => CarbonImmutable::parse('2026-12-01 23:59:58', 'UTC'),
            'received_at' => CarbonImmutable::parse('2026-12-02 00:00:03', 'UTC'),
        ]);

        $stored = DB::table('location_pings')->where('id', $ping->id)->selectRaw(
            "to_char(recorded_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') as recorded, to_char(received_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') as received"
        )->first();

        $this->assertSame('2026-12-01 23:59:58', $stored->recorded);
        $this->assertSame('2026-12-02 00:00:03', $stored->received);
    }

    public function test_coordinates_keep_six_decimal_places(): void
    {
        $ping = LocationPing::factory()->create(['latitude' => -33.868820, 'longitude' => 151.209296]);

        $raw = DB::table('location_pings')->where('id', $ping->id)->first(['latitude', 'longitude']);

        $this->assertSame('-33.868820', $raw->latitude);
        $this->assertSame('151.209296', $raw->longitude);
    }

    public function test_accuracy_and_speed_are_optional(): void
    {
        $ping = LocationPing::factory()->withoutAccuracy()->withoutSpeed()->create();

        $fresh = $ping->fresh();
        $this->assertNull($fresh->accuracy_meters);
        $this->assertNull($fresh->speed_mps);
    }

    public function test_relationships_link_pings_to_their_user_and_shift(): void
    {
        $shift = Shift::factory()->active()->create();
        $pings = LocationPing::factory()->for($shift)->count(2)->create();
        LocationPing::factory()->create();

        $this->assertEqualsCanonicalizing($pings->modelKeys(), $shift->locationPings()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($pings->modelKeys(), $shift->user->locationPings()->pluck('id')->all());
        $this->assertTrue($pings->first()->shift->is($shift));
        $this->assertTrue($pings->first()->user->is($shift->user));
    }

    public function test_factory_derives_the_user_from_the_shift(): void
    {
        $shift = Shift::factory()->active()->create();

        $ping = LocationPing::factory()->for($shift)->create();
        $standalone = LocationPing::factory()->create();

        $this->assertSame($shift->user_id, $ping->user_id);
        $this->assertSame($standalone->shift->user_id, $standalone->user_id);
    }

    public function test_database_rejects_a_ping_whose_user_does_not_own_the_shift(): void
    {
        $shift = Shift::factory()->active()->create();
        $otherRep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'location_pings_shift_owner_foreign', fn () => $this->insertPing([
            'user_id' => $otherRep->id,
            'shift_id' => $shift->id,
        ]));

        $this->assertSame(0, LocationPing::query()->count());
    }

    public function test_database_rejects_a_ping_for_a_missing_shift(): void
    {
        $rep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'location_pings_shift_owner_foreign', fn () => $this->insertPing([
            'user_id' => $rep->id,
            'shift_id' => 999999,
        ]));
    }

    public function test_database_rejects_a_duplicate_reading_in_the_same_shift(): void
    {
        $ping = LocationPing::factory()->create();

        $this->assertViolates(self::UNIQUE_VIOLATION, 'location_pings_user_id_reading_id_unique', fn () => $this->insertPing([
            'user_id' => $ping->user_id,
            'shift_id' => $ping->shift_id,
            'reading_id' => $ping->reading_id,
            'latitude' => 1.5,
            'recorded_at' => now()->subYear(),
        ]));

        $this->assertSame(1, LocationPing::query()->count());
    }

    public function test_database_rejects_reusing_a_reading_id_under_another_shift_of_the_same_user(): void
    {
        $rep = User::factory()->create();
        $firstShift = Shift::factory()->for($rep)->create();
        $secondShift = Shift::factory()->for($rep)->active()->create();
        $ping = LocationPing::factory()->for($firstShift)->create();

        $this->assertViolates(self::UNIQUE_VIOLATION, 'location_pings_user_id_reading_id_unique', fn () => $this->insertPing([
            'user_id' => $rep->id,
            'shift_id' => $secondShift->id,
            'reading_id' => $ping->reading_id,
        ]));

        $this->assertSame(1, LocationPing::query()->count());
    }

    public function test_same_reading_id_is_allowed_for_a_different_user(): void
    {
        $first = LocationPing::factory()->create();

        $second = LocationPing::factory()->create(['reading_id' => $first->reading_id]);

        $this->assertNotSame($first->user_id, $second->user_id);
        $this->assertSame(2, LocationPing::query()->where('reading_id', $first->reading_id)->count());
    }

    public function test_identical_timestamps_with_different_reading_ids_are_both_kept(): void
    {
        $shift = Shift::factory()->active()->create();
        $recordedAt = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');

        LocationPing::factory()->for($shift)->count(2)->create(['recorded_at' => $recordedAt]);

        $this->assertSame(2, $shift->locationPings()->where('recorded_at', $recordedAt)->count());
    }

    public function test_reading_id_must_be_a_uuid(): void
    {
        $shift = Shift::factory()->active()->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('invalid input syntax for type uuid');

        $this->insertPing(['user_id' => $shift->user_id, 'shift_id' => $shift->id, 'reading_id' => 'not-a-uuid']);
    }

    /**
     * @return array<string, array{string, float}>
     */
    public static function validCoordinates(): array
    {
        return [
            'south pole' => ['latitude', -90.0],
            'north pole' => ['latitude', 90.0],
            'equator' => ['latitude', 0.0],
            'antimeridian west' => ['longitude', -180.0],
            'antimeridian east' => ['longitude', 180.0],
        ];
    }

    #[DataProvider('validCoordinates')]
    public function test_accepts_boundary_coordinates(string $column, float $value): void
    {
        $ping = LocationPing::factory()->create([$column => $value]);

        $this->assertSame($value, $ping->fresh()->{$column});
    }

    /**
     * @return array<string, array{string, float, string}>
     */
    public static function invalidCoordinates(): array
    {
        return [
            'latitude below -90' => ['latitude', -90.000001, 'location_pings_latitude_range'],
            'latitude above 90' => ['latitude', 90.000001, 'location_pings_latitude_range'],
            'longitude below -180' => ['longitude', -180.000001, 'location_pings_longitude_range'],
            'longitude above 180' => ['longitude', 180.000001, 'location_pings_longitude_range'],
        ];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_rejects_out_of_range_coordinates(string $column, float $value, string $constraint): void
    {
        $shift = Shift::factory()->active()->create();

        $this->assertViolates(self::CHECK_VIOLATION, $constraint, fn () => $this->insertPing([
            'user_id' => $shift->user_id,
            'shift_id' => $shift->id,
            $column => $value,
        ]));
    }

    public function test_accepts_zero_accuracy_and_speed(): void
    {
        $ping = LocationPing::factory()->create(['accuracy_meters' => 0, 'speed_mps' => 0]);

        $fresh = $ping->fresh();
        $this->assertSame(0.0, $fresh->accuracy_meters);
        $this->assertSame(0.0, $fresh->speed_mps);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonNegativeMetrics(): array
    {
        return [
            'accuracy_meters' => ['accuracy_meters', 'location_pings_accuracy_non_negative'],
            'speed_mps' => ['speed_mps', 'location_pings_speed_non_negative'],
        ];
    }

    #[DataProvider('nonNegativeMetrics')]
    public function test_rejects_negative_accuracy_or_speed(string $column, string $constraint): void
    {
        $shift = Shift::factory()->active()->create();

        $this->assertViolates(self::CHECK_VIOLATION, $constraint, fn () => $this->insertPing([
            'user_id' => $shift->user_id,
            'shift_id' => $shift->id,
            $column => -0.1,
        ]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requiredColumns(): array
    {
        return [
            'reading_id' => ['reading_id'],
            'latitude' => ['latitude'],
            'longitude' => ['longitude'],
            'recorded_at' => ['recorded_at'],
            'received_at' => ['received_at'],
        ];
    }

    #[DataProvider('requiredColumns')]
    public function test_rejects_a_missing_required_column(string $column): void
    {
        $shift = Shift::factory()->active()->create();

        $this->assertViolates('23502', $column, fn () => $this->insertPing([
            'user_id' => $shift->user_id,
            'shift_id' => $shift->id,
            $column => null,
        ]));
    }

    public function test_deleting_a_shift_with_pings_is_restricted(): void
    {
        $ping = LocationPing::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'location_pings_shift_owner_foreign', fn () => Shift::query()->whereKey($ping->shift_id)->delete());

        $this->assertTrue(Shift::query()->whereKey($ping->shift_id)->exists());
        $this->assertSame(1, LocationPing::query()->count());
    }

    public function test_deleting_a_user_with_pings_is_restricted(): void
    {
        $ping = LocationPing::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, null, fn () => User::query()->whereKey($ping->user_id)->delete());

        $this->assertTrue(User::query()->whereKey($ping->user_id)->exists());
        $this->assertSame(1, LocationPing::query()->count());
    }

    public function test_location_ping_foreign_keys_use_restrict_on_delete(): void
    {
        $deleteActions = collect(DB::select(
            "select conname, confdeltype from pg_constraint where conrelid = 'location_pings'::regclass and contype = 'f'"
        ))->pluck('confdeltype', 'conname')->all();

        $this->assertSame([
            'location_pings_shift_owner_foreign' => 'r',
            'location_pings_user_id_foreign' => 'r',
        ], collect($deleteActions)->sortKeys()->all());
    }

    public function test_reassigning_a_shift_with_pings_to_another_user_is_restricted(): void
    {
        $ping = LocationPing::factory()->create();
        $otherRep = User::factory()->create();

        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'location_pings_shift_owner_foreign', fn () => Shift::query()->whereKey($ping->shift_id)->update(['user_id' => $otherRep->id]));

        $this->assertSame($ping->user_id, $ping->shift->fresh()->user_id);
    }

    public function test_user_and_shift_ids_cannot_be_mass_assigned(): void
    {
        $ping = new LocationPing(['user_id' => 1, 'shift_id' => 2, 'reading_id' => 'x']);

        $this->assertNull($ping->user_id);
        $this->assertNull($ping->shift_id);
        $this->assertSame('x', $ping->reading_id);
    }

    public function test_required_indexes_exist(): void
    {
        $indexes = collect(DB::select(
            "select indexname, indexdef from pg_indexes where tablename = 'location_pings'"
        ))->pluck('indexdef', 'indexname');

        $this->assertStringContainsString('UNIQUE INDEX', $indexes['location_pings_user_id_reading_id_unique']);
        $this->assertStringContainsString('(user_id, reading_id)', $indexes['location_pings_user_id_reading_id_unique']);
        $this->assertStringContainsString('(user_id, recorded_at)', $indexes['location_pings_user_id_recorded_at_index']);
        $this->assertStringContainsString('(shift_id, recorded_at)', $indexes['location_pings_shift_id_recorded_at_index']);
        $this->assertStringContainsString('(recorded_at)', $indexes['location_pings_recorded_at_index']);
    }

    /**
     * Insert a raw row, bypassing Eloquent, so only database rules apply.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function insertPing(array $overrides): void
    {
        DB::table('location_pings')->insert(array_merge([
            'reading_id' => fake()->uuid(),
            'latitude' => 12.5,
            'longitude' => 77.5,
            'recorded_at' => now()->subMinute(),
            'received_at' => now(),
            'accuracy_meters' => 10,
            'speed_mps' => 1.2,
        ], $overrides));
    }

    /**
     * Assert the callback fails with the given SQLSTATE (and constraint, if given).
     * Runs inside a savepoint so the test transaction stays usable afterwards.
     */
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
