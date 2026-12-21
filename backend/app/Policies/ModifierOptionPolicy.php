<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\ModifierOption;
use App\Models\User;

/**
 * Modifier option and recipe-rule capabilities.
 *
 * Reading rules is part of the catalog read (inventory included). Writing
 * options or rules, and simulating costs, is admin/manager only. The rule
 * payload itself carries no money, so inventory can read it.
 */
class ModifierOptionPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canReadCatalog($user);
    }

    public function view(User $user, ModifierOption $option): bool
    {
        return $this->canReadCatalog($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageCatalog($user);
    }

    public function update(User $user, ModifierOption $option): bool
    {
        return $this->canManageCatalog($user);
    }

    public function delete(User $user, ModifierOption $option): bool
    {
        return $this->canManageCatalog($user);
    }

    public function viewRules(User $user, ModifierOption $option): bool
    {
        return $this->canReadCatalog($user);
    }

    public function updateRules(User $user, ModifierOption $option): bool
    {
        return $this->canManageCatalog($user);
    }

    public function updateOutletSettings(User $user, ModifierOption $option): bool
    {
        return $this->canManageCatalog($user);
    }

    public function simulate(User $user): bool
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
