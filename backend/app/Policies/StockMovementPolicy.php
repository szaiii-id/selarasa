<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\StockMovement;
use App\Models\User;

class StockMovementPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function view(User $user, StockMovement $stockMovement): bool
    {
        return $this->canManageInventory($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    /**
     * Reversal is a correcting action and stays with admin/manager (DL-01).
     */
    public function reverse(User $user, StockMovement $stockMovement): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    private function canManageInventory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
