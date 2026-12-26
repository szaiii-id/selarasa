<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\SupplierInvoice;
use App\Models\User;

class SupplierInvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, SupplierInvoice $supplierInvoice): bool
    {
        return $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function void(User $user, SupplierInvoice $supplierInvoice): bool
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
