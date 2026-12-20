<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\ProductVariant;
use App\Models\User;

/**
 * Recipe capabilities. Compositions and costs are catalog data: inventory may
 * read the composition, while only admin and manager may preview or change it.
 */
class VariantRecipePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    public function view(User $user, ProductVariant $variant): bool
    {
        return $this->viewAny($user);
    }

    public function preview(User $user, ProductVariant $variant): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, ProductVariant $variant): bool
    {
        return $this->canManage($user);
    }

    public function delete(User $user, ProductVariant $variant): bool
    {
        return $this->canManage($user);
    }

    public function copy(User $user, ProductVariant $variant): bool
    {
        return $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
