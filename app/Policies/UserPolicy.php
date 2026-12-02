<?php

namespace App\Policies;

use App\Models\User;

class UserPolicy
{
    /**
     * Only administrators may list users.
     */
    public function viewAny(User $user): bool
    {
        return $user->isAdmin();
    }
}
