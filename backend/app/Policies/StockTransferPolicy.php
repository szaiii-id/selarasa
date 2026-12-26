<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\StockTransfer;
use App\Models\User;

class StockTransferPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function view(User $user, StockTransfer $stockTransfer): bool
    {
        return $this->canOperate($user);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function update(User $user, StockTransfer $stockTransfer): bool
    {
        return $this->canOperate($user);
    }

    public function dispatch(User $user, StockTransfer $stockTransfer): bool
    {
        return $this->canOperate($user);
    }

    public function receive(User $user, StockTransfer $stockTransfer): bool
    {
        return $this->canOperate($user);
    }

    public function cancel(User $user, StockTransfer $stockTransfer): bool
    {
        if (in_array($user->role, [Role::Admin, Role::Manager], true)) {
            return true;
        }

        return $user->role === Role::Inventory && $stockTransfer->status === StockTransfer::STATUS_IN_TRANSIT
            ? false
            : $user->role === Role::Inventory;
    }

    private function canOperate(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
