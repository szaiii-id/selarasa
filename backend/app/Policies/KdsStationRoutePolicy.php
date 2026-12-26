<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

class KdsStationRoutePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function update(User $user): bool
    {
        return $this->viewAny($user);
    }
}
