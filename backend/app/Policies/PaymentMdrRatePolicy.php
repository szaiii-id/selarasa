<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\PaymentMdrRate;
use App\Models\User;

final class PaymentMdrRatePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function create(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function update(User $user, PaymentMdrRate $rate): bool
    {
        return $user->role === Role::Admin;
    }
}
