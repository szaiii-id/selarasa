<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\Product;
use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canReadCatalog($user);
    }

    public function view(User $user, Product $product): bool
    {
        return $this->canReadCatalog($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageCatalog($user);
    }

    public function update(User $user, Product $product): bool
    {
        return $this->canManageCatalog($user);
    }

    public function delete(User $user, Product $product): bool
    {
        return $this->canManageCatalog($user);
    }

    /**
     * Inventory staff may read the catalog but never write to it.
     */
    private function canReadCatalog(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    private function canManageCatalog(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
