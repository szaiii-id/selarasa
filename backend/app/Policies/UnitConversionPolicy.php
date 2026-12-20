<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\UnitConversion;
use App\Models\User;

class UnitConversionPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function view(User $user, UnitConversion $unitConversion): bool
    {
        return $this->canManageInventory($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function update(User $user, UnitConversion $unitConversion): bool
    {
        return $this->canManageInventory($user);
    }

    public function delete(User $user, UnitConversion $unitConversion): bool
    {
        return $this->canManageInventory($user);
    }

    private function canManageInventory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
