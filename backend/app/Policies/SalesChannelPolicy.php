<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\SalesChannel;
use App\Models\User;

/**
 * Sales channels carry money (prices, commission, tax), so only the roles that
 * see financial data may read them and only admin may change them. Manager
 * write access to item availability arrives with the channel price endpoints.
 */
class SalesChannelPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canRead($user);
    }

    public function view(User $user, SalesChannel $salesChannel): bool
    {
        return $this->canRead($user);
    }

    public function create(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function update(User $user, SalesChannel $salesChannel): bool
    {
        return $user->role === Role::Admin;
    }

    public function delete(User $user, SalesChannel $salesChannel): bool
    {
        return $user->role === Role::Admin;
    }

    /**
     * Outlet money configuration (commission, tax, service charge, flags).
     * Kept separate from `update` so managers never receive the rates.
     */
    public function updateOutletConfiguration(User $user, SalesChannel $salesChannel): bool
    {
        return $user->role === Role::Admin;
    }

    /**
     * Per-channel item prices and item availability: a manager may maintain
     * these (locked PRD rule), but never the channel rates above.
     */
    public function viewChannelPrices(User $user, SalesChannel $salesChannel): bool
    {
        return $this->canRead($user);
    }

    public function updateChannelPrices(User $user, SalesChannel $salesChannel): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    private function canRead(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
