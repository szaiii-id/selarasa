<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\RawMaterialCategory;
use App\Models\User;

class RawMaterialCategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function view(User $user, RawMaterialCategory $rawMaterialCategory): bool
    {
        return $this->canManageInventory($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function update(User $user, RawMaterialCategory $rawMaterialCategory): bool
    {
        return $this->canManageInventory($user);
    }

    public function delete(User $user, RawMaterialCategory $rawMaterialCategory): bool
    {
        return $this->canManageInventory($user);
    }

    private function canManageInventory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
