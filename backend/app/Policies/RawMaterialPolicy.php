<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\RawMaterial;
use App\Models\User;

class RawMaterialPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function view(User $user, RawMaterial $rawMaterial): bool
    {
        return $this->canManageInventory($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function update(User $user, RawMaterial $rawMaterial): bool
    {
        return $this->canManageInventory($user);
    }

    public function delete(User $user, RawMaterial $rawMaterial): bool
    {
        return $this->canManageInventory($user);
    }

    /**
     * The cost trail is valuation data: admin/manager only (DL-01).
     */
    public function viewCostHistory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    /**
     * The total valuation is valuation data: admin/manager only (DL-01).
     */
    public function viewValuationSummary(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    private function canManageInventory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
