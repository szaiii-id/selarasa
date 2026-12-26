<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\SupplierPayment;
use App\Models\User;

class SupplierPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, SupplierPayment $supplierPayment): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function void(User $user, SupplierPayment $supplierPayment): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
