<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\Unit;
use App\Models\User;

class UnitPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function view(User $user, Unit $unit): bool
    {
        return $this->canManageInventory($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function update(User $user, Unit $unit): bool
    {
        return $this->canManageInventory($user);
    }

    public function delete(User $user, Unit $unit): bool
    {
        return $this->canManageInventory($user);
    }

    private function canManageInventory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
