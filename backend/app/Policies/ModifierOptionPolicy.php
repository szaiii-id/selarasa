<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Modifier capabilities. Reading the modifier catalog is open to inventory,
 * but only admin and manager may simulate costs or margins: the simulation
 * payload carries HPP, price and margin figures.
 */
class ModifierOptionPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    public function simulate(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
