<?php

namespace App\Policies;

use App\Models\Shift;
use App\Models\User;

class ShiftPolicy
{
    /**
     * Only reps may start their own shift.
     */
    public function start(User $user): bool
    {
        return $user->isRep();
    }

    /**
     * Only reps may end their own shift.
     */
    public function end(User $user): bool
    {
        return $user->isRep();
    }

    /**
     * Only the rep who owns the shift may upload GPS readings to it.
     */
    public function uploadLocations(User $user, Shift $shift): bool
    {
        return $user->isRep() && $shift->user_id === $user->id;
    }
}
