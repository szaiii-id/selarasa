<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\ProductVariant;
use App\Models\User;

class ProductVariantPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canReadCatalog($user);
    }

    public function view(User $user, ProductVariant $productVariant): bool
    {
        return $this->canReadCatalog($user);
    }

    public function create(User $user): bool
    {
        return $this->canManageCatalog($user);
    }

    public function update(User $user, ProductVariant $productVariant): bool
    {
        return $this->canManageCatalog($user);
    }

    public function delete(User $user, ProductVariant $productVariant): bool
    {
        return $this->canManageCatalog($user);
    }

    /**
     * Outlet price/availability is a write: inventory and cashier are denied.
     */
    public function updateOutletSettings(User $user, ProductVariant $productVariant): bool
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
