<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\StockMovementRequest;
use App\Models\User;

class StockMovementRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManageInventory($user);
    }

    public function view(User $user, StockMovementRequest $stockMovementRequest): bool
    {
        return $this->canManageInventory($user);
    }

    /**
     * Approve or reject: only admin and manager. Inventory submits, it does
     * not decide.
     */
    public function review(User $user, StockMovementRequest $stockMovementRequest): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    private function canManageInventory(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
