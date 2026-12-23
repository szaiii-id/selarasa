<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\OutletPaymentSetting;
use App\Models\User;

/**
 * Payment policy: managers may read, only admins may change it.
 */
class OutletPaymentSettingPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function view(User $user, OutletPaymentSetting $setting): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, OutletPaymentSetting $setting): bool
    {
        return $user->role === Role::Admin;
    }
}
