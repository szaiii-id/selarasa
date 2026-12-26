<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\PurchaseOrder;
use App\Models\User;

class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->canManage($user);
    }

    public function issue(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->canManage($user);
    }

    public function cancel(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->canManage($user);
    }

    public function shortClose(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->canManage($user);
    }

    public function export(User $user): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
