<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SalesRep;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AuthenticatesTrackingUsers;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use AuthenticatesTrackingUsers;
    use RefreshDatabase;

    private const ZONE = '6.9261,79.8602;6.9261,79.8622;6.9281,79.8622;6.9281,79.8602';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 18:30', 'Asia/Colombo'));
    }

    public function test_every_api_endpoint_rejects_unauthenticated_requests(): void
    {
        $salesRep = SalesRep::factory()->create();

        $this->postJson(route('api.v1.locations.store'), ['pings' => [$this->validPing()]])->assertUnauthorized();
        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '2026-11-20']))->assertUnauthorized();
        $this->getJson(route('api.v1.zones.visits', ['date' => '2026-11-20', 'polygon' => self::ZONE]))->assertUnauthorized();
        $this->assertDatabaseCount('location_pings', 0);
    }

    public function test_a_device_uploads_with_its_real_token_until_the_token_is_revoked(): void
    {
        $device = Device::factory()->create();
        $token = $device->createToken('phone', [Device::ABILITY_UPLOAD_LOCATIONS])->plainTextToken;

        $this->withToken($token)
            ->postJson(route('api.v1.locations.store'), ['pings' => [$this->validPing()]])
            ->assertCreated();
        $this->assertDatabaseHas('location_pings', ['sales_rep_id' => $device->sales_rep_id]);

        $device->tokens()->delete();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson(route('api.v1.locations.store'), ['pings' => [$this->validPing('10:00:00')]])
            ->assertUnauthorized();
    }

    public function test_a_device_token_cannot_read_reports(): void
    {
        $salesRep = SalesRep::factory()->create();
        $this->actingAsDeviceOf($salesRep);

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '2026-11-20']))->assertForbidden();
        $this->getJson(route('api.v1.zones.visits', ['date' => '2026-11-20', 'polygon' => self::ZONE]))->assertForbidden();
    }

    public function test_a_device_token_with_report_abilities_is_still_refused_by_the_policy(): void
    {
        $device = Device::factory()->create();
        Sanctum::actingAs($device, [User::ABILITY_READ_REPORTS]);

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $device->salesRep, 'date' => '2026-11-20']))->assertForbidden();
    }

    public function test_a_manager_token_cannot_upload_locations(): void
    {
        $this->actingAsReportsManager(SalesRep::factory()->create());

        $this->postJson(route('api.v1.locations.store'), ['pings' => [$this->validPing()]])->assertForbidden();
        $this->assertDatabaseCount('location_pings', 0);
    }

    public function test_a_manager_token_without_the_reports_ability_is_refused(): void
    {
        $manager = User::factory()->manager()->create();
        $salesRep = SalesRep::factory()->managedBy($manager)->create();
        Sanctum::actingAs($manager, ['something-else']);

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '2026-11-20']))->assertForbidden();
    }

    public function test_a_non_manager_user_is_refused_even_with_the_reports_ability(): void
    {
        $user = User::factory()->create();
        $salesRep = SalesRep::factory()->managedBy($user)->create();
        Sanctum::actingAs($user, [User::ABILITY_READ_REPORTS]);

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '2026-11-20']))->assertForbidden();
        $this->getJson(route('api.v1.zones.visits', ['date' => '2026-11-20', 'polygon' => self::ZONE]))->assertForbidden();
    }

    public function test_a_manager_cannot_read_another_teams_rep_through_the_api(): void
    {
        $foreignRep = SalesRep::factory()->managedBy(User::factory()->manager()->create())->create();
        $this->actingAsReportsManager();

        $this->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $foreignRep, 'date' => '2026-11-20']))->assertNotFound();
    }

    public function test_guests_are_redirected_to_the_login_page(): void
    {
        $salesRep = SalesRep::factory()->create();

        $this->get(route('sales-reps.index'))->assertRedirect(route('login'));
        $this->get(route('sales-reps.day', $salesRep))->assertRedirect(route('login'));
    }

    public function test_a_manager_can_sign_in_and_out(): void
    {
        $manager = User::factory()->manager()->create(['password' => 'correct-horse-battery']);

        $this->post(route('login.store'), ['email' => $manager->email, 'password' => 'correct-horse-battery'])
            ->assertRedirect(route('sales-reps.index'));
        $this->assertAuthenticatedAs($manager);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_wrong_password_is_rejected(): void
    {
        $manager = User::factory()->manager()->create(['password' => 'correct-horse-battery']);

        $this->from(route('login'))
            ->post(route('login.store'), ['email' => $manager->email, 'password' => 'wrong'])
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => 'These credentials do not match our records.']);
        $this->assertGuest();
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        $manager = User::factory()->manager()->create();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('login.store'), ['email' => $manager->email, 'password' => 'wrong']);
        }

        $this->post(route('login.store'), ['email' => $manager->email, 'password' => 'wrong'])->assertTooManyRequests();
    }

    public function test_a_signed_in_user_who_is_not_a_manager_cannot_see_tracking_pages(): void
    {
        $user = User::factory()->create();
        $salesRep = SalesRep::factory()->managedBy($user)->create();

        $this->actingAs($user)->get(route('sales-reps.index'))->assertForbidden();
        $this->actingAs($user)->get(route('sales-reps.day', $salesRep))->assertForbidden();
    }

    public function test_a_manager_cannot_open_another_teams_day_page(): void
    {
        $manager = User::factory()->manager()->create();
        $foreignRep = SalesRep::factory()->managedBy(User::factory()->manager()->create())->create();

        $this->actingAs($manager)->get(route('sales-reps.day', $foreignRep))->assertNotFound();
    }

    /**
     * @return array{latitude: float, longitude: float, recorded_at: string}
     */
    private function validPing(string $localTime = '09:00:00'): array
    {
        return ['latitude' => 6.9271, 'longitude' => 79.8612, 'recorded_at' => "2026-11-20T{$localTime}+05:30"];
    }
}
