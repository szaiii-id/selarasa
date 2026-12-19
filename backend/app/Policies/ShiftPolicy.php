<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\Shift;
use App\Models\User;

class ShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageShifts($user);
    }

    public function view(User $user, Shift $shift): bool
    {
        return $this->canManageShifts($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageShifts($user);
    }

    public function update(User $user, Shift $shift): bool
    {
        return $this->canManageShifts($user);
    }

    public function delete(User $user, Shift $shift): bool
    {
        return $this->canManageShifts($user);
    }

    private function canManageShifts(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
