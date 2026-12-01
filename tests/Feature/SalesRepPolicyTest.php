<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SalesRep;
use App\Models\User;
use App\Policies\SalesRepPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesRepPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_manager_can_view_reps_on_their_own_team(): void
    {
        $manager = User::factory()->manager()->create();
        $salesRep = SalesRep::factory()->managedBy($manager)->create();

        $this->assertTrue((new SalesRepPolicy)->viewAny($manager));
        $this->assertTrue((new SalesRepPolicy)->view($manager, $salesRep)->allowed());
    }

    public function test_a_manager_is_told_another_teams_rep_does_not_exist(): void
    {
        $manager = User::factory()->manager()->create();
        $foreignRep = SalesRep::factory()->managedBy(User::factory()->manager()->create())->create();

        $response = (new SalesRepPolicy)->view($manager, $foreignRep);

        $this->assertTrue($response->denied());
        $this->assertSame(404, $response->status());
    }

    public function test_an_unassigned_rep_is_hidden_from_managers(): void
    {
        $manager = User::factory()->manager()->create();

        $this->assertSame(404, (new SalesRepPolicy)->view($manager, SalesRep::factory()->create())->status());
    }

    public function test_a_user_who_is_not_a_manager_is_refused(): void
    {
        $user = User::factory()->create();
        $salesRep = SalesRep::factory()->managedBy($user)->create();

        $this->assertFalse((new SalesRepPolicy)->viewAny($user));
        $this->assertTrue((new SalesRepPolicy)->view($user, $salesRep)->denied());
        $this->assertNull((new SalesRepPolicy)->view($user, $salesRep)->status());
    }

    public function test_a_device_is_never_allowed_to_read_tracking_data(): void
    {
        $device = Device::factory()->create();

        $this->assertFalse((new SalesRepPolicy)->viewAny($device));
        $this->assertTrue((new SalesRepPolicy)->view($device, $device->salesRep)->denied());
    }
}
