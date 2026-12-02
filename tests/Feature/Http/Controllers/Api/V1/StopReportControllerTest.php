<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Models\RepDaySummary;
use App\Models\Shift;
use App\Models\User;
use App\Services\Tracking\LocationIngestor;
use App\Services\Tracking\ShiftDayProcessor;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StopReportControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_401_when_unauthenticated(): void
    {
        $rep = User::factory()->create();

        $this->getJson(route('api.v1.reps.stops', ['user' => $rep, 'date' => '2026-12-01']))
            ->assertUnauthorized();
    }

    public function test_returns_403_for_a_rep_user(): void
    {
        $rep = User::factory()->create();
        Sanctum::actingAs($rep);

        $this->getJson(route('api.v1.reps.stops', ['user' => $rep, 'date' => '2026-12-01']))
            ->assertForbidden();
    }

    public function test_validates_date_and_requires_target_user_to_be_a_rep(): void
    {
        $admin = User::factory()->admin()->create();
        $rep = User::factory()->create();
        Sanctum::actingAs($admin);

        $this->getJson(route('api.v1.reps.stops', ['user' => $rep, 'date' => 'not-a-date']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);

        $this->getJson(route('api.v1.reps.stops', ['user' => $admin, 'date' => '2026-12-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['user']);
    }

    public function test_combines_multiple_shifts_on_same_date_and_uses_live_calculation_when_stale(): void
    {
        $admin = User::factory()->admin()->create();
        $rep = User::factory()->create();
        $ingestor = app(LocationIngestor::class);
        $processor = app(ShiftDayProcessor::class);

        // Morning shift: processed and fresh (1 qualifying 20-min stop).
        $morning = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 09:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC'),
        ]);
        $ingestor->ingest($rep, $morning, $this->stationaryBlock('2026-12-01 09:10:00', 20, 12.9710, 77.5920));
        $processor->process($morning, '2026-12-01');

        // Afternoon shift: processed first with 0 stops, then a new 20-min stop is uploaded making it stale.
        $afternoon = Shift::factory()->for($rep)->create([
            'started_at' => CarbonImmutable::parse('2026-12-01 14:00:00', 'UTC'),
            'ended_at' => CarbonImmutable::parse('2026-12-01 16:00:00', 'UTC'),
        ]);
        $ingestor->ingest($rep, $afternoon, $this->stationaryBlock('2026-12-01 14:00:00', 5, 12.9750, 77.5950));
        $staleSummary = $processor->process($afternoon, '2026-12-01');
        $this->assertFalse($staleSummary->is_stale);

        // Upload a 20-min stop on the afternoon shift -> revision bumps and summary becomes stale.
        $ingestor->ingest($rep, $afternoon, $this->stationaryBlock('2026-12-01 14:30:00', 20, 12.9800, 77.6000));
        $this->assertTrue(RepDaySummary::query()->whereKey($staleSummary->id)->value('is_stale'));

        Sanctum::actingAs($admin);

        $response = $this->getJson(route('api.v1.reps.stops', ['user' => $rep, 'date' => '2026-12-01']));

        $response->assertOk()
            ->assertJsonCount(2, 'data.stops')
            ->assertJsonPath('data.stops.0.shift_id', $morning->id)
            ->assertJsonPath('data.stops.1.shift_id', $afternoon->id)
            ->assertJsonPath('data.routes.0.source', 'summary')
            ->assertJsonPath('data.routes.1.source', 'live');
    }

    public function test_seeded_demo_journeys_match_expected_stops(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 12:00:00', 'UTC'));
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('role', UserRole::Admin)->firstOrFail();
        $jordan = User::query()->where('email', 'jordan.rep@example.test')->firstOrFail();
        $casey = User::query()->where('email', 'casey.rep@example.test')->firstOrFail();
        Sanctum::actingAs($admin);

        $jordanResponse = $this->getJson(route('api.v1.reps.stops', ['user' => $jordan, 'date' => '2026-12-01']))
            ->assertOk()
            ->assertJsonCount(3, 'data.stops')
            ->assertJsonPath('data.routes.0.source', 'summary');

        foreach ($jordanResponse->json('data.stops') as $stop) {
            $this->assertGreaterThanOrEqual(900, $stop['duration_seconds']);
        }

        $this->getJson(route('api.v1.reps.stops', ['user' => $casey, 'date' => '2026-12-01']))
            ->assertOk()
            ->assertJsonCount(3, 'data.stops');
    }

    /**
     * @return list<array{reading_id: string, latitude: float, longitude: float, recorded_at: CarbonImmutable, accuracy_meters: float, speed_mps: float}>
     */
    private function stationaryBlock(string $startUtc, int $minutes, float $lat, float $lng): array
    {
        $start = CarbonImmutable::parse($startUtc, 'UTC');
        $readings = [];

        for ($i = 0; $i <= $minutes * 2; $i++) {
            $readings[] = [
                'reading_id' => (string) Str::uuid(),
                'latitude' => $lat + sin($i) * 0.00004,
                'longitude' => $lng + cos($i) * 0.00004,
                'recorded_at' => $start->addSeconds($i * 30),
                'accuracy_meters' => 6.0,
                'speed_mps' => 0.0,
            ];
        }

        return $readings;
    }
}
