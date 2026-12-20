<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Catalogue policy. The food cost target drives pricing suggestions, so only
 * the roles that see financial data may read it, and only admin may change it.
 */
class OutletCatalogSettingPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function update(User $user): bool
    {
        return $user->role === Role::Admin;
    }
}
