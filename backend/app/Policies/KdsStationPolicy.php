<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\KdsStation;
use App\Models\User;

class KdsStationPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function view(User $user, KdsStation $station): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function update(User $user, KdsStation $station): bool
    {
        return $this->create($user);
    }

    public function delete(User $user, KdsStation $station): bool
    {
        return $this->create($user);
    }
}
