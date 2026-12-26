<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\Supplier;
use App\Models\User;

class SupplierPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canRead($user);
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return $this->canRead($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $this->canManage($user);
    }

    public function delete(User $user, Supplier $supplier): bool
    {
        return $this->canManage($user);
    }

    public function manageItems(User $user, Supplier $supplier): bool
    {
        return $this->canManage($user);
    }

    private function canRead(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    private function canManage(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
