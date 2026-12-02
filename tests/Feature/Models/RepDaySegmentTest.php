<?php

namespace Tests\Feature\Models;

use App\Enums\SegmentType;
use App\Models\RepDaySegment;
use App\Models\RepDaySummary;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RepDaySegmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const UNIQUE_VIOLATION = '23505';

    private const FOREIGN_KEY_VIOLATION = '23503';

    private const CHECK_VIOLATION = '23514';

    public function test_persists_stop_and_move_segments_with_expected_casts(): void
    {
        $summary = RepDaySummary::factory()->create();

        $stop = RepDaySegment::factory()->for($summary)->stop()->create([
            'sequence' => 0,
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 09:20:00', 'UTC'),
            'duration_seconds' => 1200,
            'latitude' => 12.971599,
            'longitude' => 77.594566,
            'distance_meters' => 0,
            'point_count' => 25,
        ]);

        $move = RepDaySegment::factory()->for($summary)->move()->create([
            'sequence' => 1,
            'started_at' => CarbonImmutable::parse('2026-12-01 09:20:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 09:35:00', 'UTC'),
            'duration_seconds' => 900,
            'distance_meters' => 842.75,
            'point_count' => 40,
            'path_polyline' => '_p~iF~ps|U_ulLnnqC',
        ]);

        $freshStop = $stop->fresh();
        $freshMove = $move->fresh();

        $this->assertTrue($freshStop->repDaySummary->is($summary));
        $this->assertSame(SegmentType::Stop, $freshStop->type);
        $this->assertSame(12.971599, $freshStop->latitude);
        $this->assertSame(77.594566, $freshStop->longitude);
        $this->assertSame(0.0, $freshStop->distance_meters);
        $this->assertInstanceOf(CarbonImmutable::class, $freshStop->started_at);

        $this->assertSame(SegmentType::Move, $freshMove->type);
        $this->assertNull($freshMove->latitude);
        $this->assertNull($freshMove->longitude);
        $this->assertSame(842.75, $freshMove->distance_meters);
        $this->assertSame('_p~iF~ps|U_ulLnnqC', $freshMove->path_polyline);
    }

    public function test_does_not_duplicate_user_id_or_shift_id_columns(): void
    {
        $this->assertFalse(Schema::hasColumn('rep_day_segments', 'user_id'));
        $this->assertFalse(Schema::hasColumn('rep_day_segments', 'shift_id'));
    }

    public function test_database_rejects_duplicate_sequence_within_the_same_summary(): void
    {
        $summary = RepDaySummary::factory()->create();
        RepDaySegment::factory()->for($summary)->create(['sequence' => 0]);

        $this->assertViolates(self::UNIQUE_VIOLATION, 'rep_day_segments_rep_day_summary_id_sequence_unique', fn () => $this->insertSegment([
            'rep_day_summary_id' => $summary->id,
            'sequence' => 0,
        ]));
    }

    public function test_allows_same_sequence_number_on_different_summaries(): void
    {
        $first = RepDaySegment::factory()->create(['sequence' => 0]);
        $second = RepDaySegment::factory()->create(['sequence' => 0]);

        $this->assertNotSame($first->rep_day_summary_id, $second->rep_day_summary_id);
    }

    public function test_database_rejects_a_missing_summary_foreign_key(): void
    {
        $this->assertViolates(self::FOREIGN_KEY_VIOLATION, 'rep_day_segments_rep_day_summary_id_foreign', fn () => $this->insertSegment([
            'rep_day_summary_id' => 999999,
        ]));
    }

    public function test_database_rejects_invalid_segment_type(): void
    {
        $summary = RepDaySummary::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, 'rep_day_segments_type_check', fn () => $this->insertSegment([
            'rep_day_summary_id' => $summary->id,
            'type' => 'idle',
        ]));
    }

    public function test_database_rejects_ended_at_before_started_at(): void
    {
        $summary = RepDaySummary::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, 'rep_day_segments_ended_after_started', fn () => $this->insertSegment([
            'rep_day_summary_id' => $summary->id,
            'started_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 09:59:59', 'UTC'),
        ]));
    }

    /**
     * @return array<string, array{string, float, string}>
     */
    public static function invalidCoordinates(): array
    {
        return [
            'latitude below -90' => ['latitude', -90.000001, 'rep_day_segments_latitude_range'],
            'latitude above 90' => ['latitude', 90.000001, 'rep_day_segments_latitude_range'],
            'longitude below -180' => ['longitude', -180.000001, 'rep_day_segments_longitude_range'],
            'longitude above 180' => ['longitude', 180.000001, 'rep_day_segments_longitude_range'],
        ];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_rejects_out_of_range_coordinates(string $column, float $value, string $constraint): void
    {
        $summary = RepDaySummary::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, $constraint, fn () => $this->insertSegment([
            'rep_day_summary_id' => $summary->id,
            $column => $value,
        ]));
    }

    /**
     * @return array<string, array{string, int|float, string}>
     */
    public static function negativeColumns(): array
    {
        return [
            'sequence' => ['sequence', -1, 'rep_day_segments_sequence_non_negative'],
            'duration_seconds' => ['duration_seconds', -1, 'rep_day_segments_duration_non_negative'],
            'distance_meters' => ['distance_meters', -0.01, 'rep_day_segments_distance_non_negative'],
            'point_count' => ['point_count', -1, 'rep_day_segments_point_count_non_negative'],
        ];
    }

    #[DataProvider('negativeColumns')]
    public function test_rejects_negative_numeric_values(string $column, int|float $value, string $constraint): void
    {
        $summary = RepDaySummary::factory()->create();

        $this->assertViolates(self::CHECK_VIOLATION, $constraint, fn () => $this->insertSegment([
            'rep_day_summary_id' => $summary->id,
            $column => $value,
        ]));
    }

    public function test_rep_day_summary_id_cannot_be_mass_assigned(): void
    {
        $segment = new RepDaySegment(['rep_day_summary_id' => 42, 'sequence' => 0]);

        $this->assertNull($segment->rep_day_summary_id);
        $this->assertSame(0, $segment->sequence);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function insertSegment(array $overrides): void
    {
        DB::table('rep_day_segments')->insert(array_merge([
            'sequence' => 0,
            'type' => 'stop',
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 09:20:00', 'UTC'),
            'duration_seconds' => 1200,
            'latitude' => 12.5,
            'longitude' => 77.5,
            'distance_meters' => 0,
            'point_count' => 10,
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
