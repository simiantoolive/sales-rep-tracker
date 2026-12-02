<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\LocationIngestor;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ZoneVisitControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DEMO_ZONE = [
        [12.973, 77.593],
        [12.973, 77.598],
        [12.978, 77.598],
        [12.978, 77.593],
    ];

    public function test_returns_401_when_unauthenticated(): void
    {
        $this->getJson(route('api.v1.zones.visits', [
            'date' => '2026-12-01',
            'polygon' => json_encode(self::DEMO_ZONE),
        ]))->assertUnauthorized();
    }

    public function test_returns_403_for_a_rep_user(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson(route('api.v1.zones.visits', [
            'date' => '2026-12-01',
            'polygon' => json_encode(self::DEMO_ZONE),
        ]))->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPolygons(): array
    {
        return [
            'malformed json' => ['not-json'],
            'too few vertices' => [json_encode([[12.97, 77.59], [12.98, 77.60]])],
            'out of range latitude' => [json_encode([[95.0, 77.59], [12.97, 77.60], [12.98, 77.59]])],
            'collinear zero area' => [json_encode([[12.97, 77.59], [12.98, 77.59], [12.99, 77.59]])],
            'self-intersecting bow tie' => [json_encode([[12.97, 77.59], [12.98, 77.60], [12.98, 77.59], [12.97, 77.60]])],
        ];
    }

    #[DataProvider('invalidPolygons')]
    public function test_rejects_invalid_polygons_with_422(string $polygon): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson(route('api.v1.zones.visits', [
            'date' => '2026-12-01',
            'polygon' => $polygon,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['polygon']);
    }

    public function test_calculates_exact_boundary_crossing_and_combines_repeated_visits_without_double_counting(): void
    {
        $admin = User::factory()->admin()->create();
        $rep = User::factory()->create();
        $shift = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 11:00:00', 'UTC'),
        ]);

        // Square zone: lat [12.973, 12.978], lng [77.593, 77.598].
        // Visit 1: outside (12.972) at 09:00 -> inside (12.974) at 09:02 (crosses 12.973 halfway at 09:01 -> 60s inside)
        //          -> stays inside (12.974) until 09:05 (+180s) -> outside (12.972) at 09:07 (exits halfway at 09:06 -> +60s)
        //          => Visit 1 = 300s (09:01 to 09:06).
        // Visit 2: outside (12.972) at 09:10 -> inside (12.974) at 09:12 (enters at 09:11 -> 60s)
        //          -> outside (12.972) at 09:14 (exits at 09:13 -> +60s)
        //          => Visit 2 = 120s (09:11 to 09:13).
        // Total = 420s across 2 visits.
        $points = [
            ['2026-12-01 09:00:00', 12.972, 77.595],
            ['2026-12-01 09:02:00', 12.974, 77.595],
            ['2026-12-01 09:05:00', 12.974, 77.595],
            ['2026-12-01 09:07:00', 12.972, 77.595],
            ['2026-12-01 09:10:00', 12.972, 77.595],
            ['2026-12-01 09:12:00', 12.974, 77.595],
            ['2026-12-01 09:14:00', 12.972, 77.595],
        ];

        $readings = array_map(static fn (array $p): array => [
            'reading_id' => (string) Str::uuid(),
            'latitude' => $p[1],
            'longitude' => $p[2],
            'recorded_at' => CarbonImmutable::parse($p[0], 'UTC'),
            'accuracy_meters' => 5.0,
            'speed_mps' => 1.0,
        ], $points);

        app(LocationIngestor::class)->ingest($rep, $shift, $readings);
        Sanctum::actingAs($admin);

        $this->getJson(route('api.v1.zones.visits', [
            'date' => '2026-12-01',
            'polygon' => json_encode(self::DEMO_ZONE),
        ]))->assertOk()
            ->assertJsonCount(1, 'data.visitors')
            ->assertJsonPath('data.visitors.0.user_id', $rep->id)
            ->assertJsonPath('data.visitors.0.visit_count', 2)
            ->assertJsonPath('data.visitors.0.total_seconds', 420);
    }

    public function test_seeded_demo_zone_returns_both_reps_with_expected_distinct_durations(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('role', UserRole::Admin)->firstOrFail();
        Sanctum::actingAs($admin);

        $response = $this->getJson(route('api.v1.zones.visits', [
            'date' => '2026-12-01',
            'polygon' => json_encode(self::DEMO_ZONE),
        ]))->assertOk()
            ->assertJsonCount(2, 'data.visitors');

        $visitors = $response->json('data.visitors');
        // Jordan (~44 min) spent more time inside than Casey (~33 min).
        $this->assertSame('jordan.rep@example.test', $visitors[0]['email']);
        $this->assertSame('casey.rep@example.test', $visitors[1]['email']);
        $this->assertGreaterThan($visitors[1]['total_seconds'], $visitors[0]['total_seconds']);
        $this->assertGreaterThan(2400, $visitors[0]['total_seconds']);
        $this->assertGreaterThan(1800, $visitors[1]['total_seconds']);
    }
}
