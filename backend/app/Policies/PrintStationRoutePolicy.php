<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\PrintStationRoute;
use App\Models\User;

class PrintStationRoutePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function view(User $user, PrintStationRoute $route): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function update(User $user, PrintStationRoute $route): bool
    {
        return $user->role === Role::Admin;
    }

    public function delete(User $user, PrintStationRoute $route): bool
    {
        return $user->role === Role::Admin;
    }
}
