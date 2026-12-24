<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Outlet;
use App\Models\User;

class OutletPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->roleValue(), ['admin', 'manager', 'inventory'], true);
    }

    public function view(User $user, Outlet $model): bool
    {
        if ($user->roleValue() === 'admin') {
            return true;
        }

        return $user->hasOutletAccess($model->id);
    }

    public function create(User $user): bool
    {
        return $user->roleValue() === 'admin';
    }

    public function update(User $user, Outlet $model): bool
    {
        return $user->roleValue() === 'admin';
    }

    public function delete(User $user, Outlet $model): bool
    {
        return $user->roleValue() === 'admin';
    }
}
