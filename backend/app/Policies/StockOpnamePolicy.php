<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\StockOpname;
use App\Models\User;

/**
 * RBAC for stock opname sessions (PRD-SR-REP-002 v1.1).
 *
 * - cashier: denied every action,
 * - inventory: may view, create, start, edit (count) and submit,
 * - admin/manager: full lifecycle including approve, reject and cancel.
 */
class StockOpnamePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function view(User $user, StockOpname $stockOpname): bool
    {
        return $this->canOperate($user);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function update(User $user, StockOpname $stockOpname): bool
    {
        return $this->canOperate($user);
    }

    public function start(User $user, StockOpname $stockOpname): bool
    {
        return $this->canOperate($user);
    }

    public function submit(User $user, StockOpname $stockOpname): bool
    {
        return $this->canOperate($user);
    }

    public function approve(User $user, StockOpname $stockOpname): bool
    {
        return $this->canApprove($user);
    }

    public function reject(User $user, StockOpname $stockOpname): bool
    {
        return $this->canApprove($user);
    }

    public function cancel(User $user, StockOpname $stockOpname): bool
    {
        return $this->canApprove($user);
    }

    private function canOperate(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }

    private function canApprove(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }
}
