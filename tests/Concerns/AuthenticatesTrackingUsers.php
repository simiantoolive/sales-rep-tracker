<?php

namespace Tests\Concerns;

use App\Models\Device;
use App\Models\SalesRep;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * Authenticates as the actors of the tracking system.
 */
trait AuthenticatesTrackingUsers
{
    /**
     * A manager holding a reports API token, who manages the given reps.
     */
    protected function actingAsReportsManager(SalesRep ...$salesReps): User
    {
        $manager = User::factory()->manager()->create();

        foreach ($salesReps as $salesRep) {
            $salesRep->update(['manager_id' => $manager->id]);
        }

        Sanctum::actingAs($manager, [User::ABILITY_READ_REPORTS]);

        return $manager;
    }

    /**
     * The rep's company phone holding an upload token.
     */
    protected function actingAsDeviceOf(SalesRep $salesRep): Device
    {
        $device = Device::factory()->for($salesRep)->create();

        Sanctum::actingAs($device, [Device::ABILITY_UPLOAD_LOCATIONS]);

        return $device;
    }
}
