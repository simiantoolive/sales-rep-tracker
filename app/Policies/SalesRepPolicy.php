<?php

namespace App\Policies;

use App\Models\SalesRep;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Only managers can read tracking data, and only for the reps on their team.
 *
 * The parameter accepts any authenticatable because devices also authenticate
 * through Sanctum; a device must never be granted access to reports.
 */
class SalesRepPolicy
{
    /**
     * Whether the user may list reps and run cross-rep reports (scoped to their team).
     */
    public function viewAny(Authenticatable $user): bool
    {
        return $user instanceof User && $user->is_manager;
    }

    /**
     * Whether the user may view a rep's tracking data. Reps on another
     * manager's team are reported as missing so their existence is not leaked.
     */
    public function view(Authenticatable $user, SalesRep $salesRep): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny('Only managers can view tracking data.');
        }

        return $salesRep->manager_id === $user->getAuthIdentifier()
            ? Response::allow()
            : Response::denyAsNotFound();
    }
}
