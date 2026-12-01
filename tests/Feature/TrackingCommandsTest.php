<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SalesRep;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class TrackingCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_device_assigns_the_phone_and_prints_a_working_upload_token(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 18:30', 'Asia/Colombo'));
        $salesRep = SalesRep::factory()->create(['employee_code' => 'REP-0042']);

        $exitCode = Artisan::call('tracking:register-device', ['employee_code' => 'REP-0042', 'identifier' => 'PHONE-7', '--name' => 'Galaxy']);
        $token = $this->lastOutputLine();

        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('devices', ['identifier' => 'PHONE-7', 'sales_rep_id' => $salesRep->id]);
        $this->withToken($token)
            ->postJson(route('api.v1.locations.store'), ['pings' => [['latitude' => 6.9, 'longitude' => 79.8, 'recorded_at' => '2026-11-20T09:00:00+05:30']]])
            ->assertCreated();
    }

    public function test_re_registering_a_device_revokes_its_previous_token_and_can_reassign_it(): void
    {
        SalesRep::factory()->create(['employee_code' => 'REP-0001']);
        $newRep = SalesRep::factory()->create(['employee_code' => 'REP-0002']);

        Artisan::call('tracking:register-device', ['employee_code' => 'REP-0001', 'identifier' => 'PHONE-7']);
        Artisan::call('tracking:register-device', ['employee_code' => 'REP-0002', 'identifier' => 'PHONE-7']);

        $device = Device::query()->sole();
        $this->assertSame($newRep->id, $device->sales_rep_id);
        $this->assertSame(1, $device->tokens()->count());
    }

    public function test_register_device_fails_for_an_unknown_rep(): void
    {
        $this->artisan('tracking:register-device', ['employee_code' => 'NOPE', 'identifier' => 'PHONE-7'])
            ->expectsOutputToContain('No sales rep has that employee code.')
            ->assertFailed();

        $this->assertDatabaseCount('devices', 0);
    }

    public function test_create_manager_creates_a_manager_with_a_generated_password_and_assigns_reps(): void
    {
        $salesRep = SalesRep::factory()->create(['employee_code' => 'REP-0001']);
        SalesRep::factory()->create(['employee_code' => 'REP-0002']);

        Artisan::call('tracking:create-manager', ['email' => 'lead@example.com', '--assign' => ['REP-0001']]);
        $password = $this->lastOutputLine();

        $manager = User::query()->where('email', 'lead@example.com')->sole();
        $this->assertTrue($manager->is_manager);
        $this->assertSame($manager->id, $salesRep->fresh()->manager_id);
        $this->assertSame(1, $manager->salesReps()->count());
        $this->post(route('login.store'), ['email' => 'lead@example.com', 'password' => $password])->assertRedirect(route('sales-reps.index'));
    }

    public function test_issue_manager_token_prints_a_working_reports_token(): void
    {
        $manager = User::factory()->manager()->create(['email' => 'lead@example.com']);
        $salesRep = SalesRep::factory()->managedBy($manager)->create();

        Artisan::call('tracking:issue-manager-token', ['email' => 'lead@example.com']);

        $this->withToken($this->lastOutputLine())
            ->getJson(route('api.v1.sales-reps.stops', ['salesRep' => $salesRep, 'date' => '2026-11-20']))
            ->assertOk();
    }

    public function test_issue_manager_token_refuses_non_managers(): void
    {
        User::factory()->create(['email' => 'staff@example.com']);

        $this->artisan('tracking:issue-manager-token', ['email' => 'staff@example.com'])->assertFailed();
    }

    private function lastOutputLine(): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));

        return end($lines);
    }
}
