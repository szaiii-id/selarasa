<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\ModifierGroup;
use App\Models\User;

/**
 * Modifier group capabilities. Inventory may read the catalog, only admin and
 * manager may change it.
 */
class ModifierGroupPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canReadCatalog($user);
    }

    public function view(User $user, ModifierGroup $group): bool
    {
        return $this->canReadCatalog($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageCatalog($user);
    }

    public function update(User $user, ModifierGroup $group): bool
    {
        return $this->canManageCatalog($user);
    }

    public function delete(User $user, ModifierGroup $group): bool
    {
        return $this->canManageCatalog($user);
    }

    public function viewAttachments(User $user): bool
    {
        return $this->canReadCatalog($user);
    }

    public function attach(User $user): bool
    {
        return $this->canManageCatalog($user);
    }

    private function canReadCatalog(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    private function canManageCatalog(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
