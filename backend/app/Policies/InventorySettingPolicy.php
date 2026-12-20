<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\InventorySetting;
use App\Models\User;

class InventorySettingPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    public function view(User $user, InventorySetting $setting): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Only an admin may change the anomaly threshold.
     */
    public function update(User $user, InventorySetting $setting): bool
    {
        return $user->role === Role::Admin;
    }
}
