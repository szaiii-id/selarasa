<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\Order;
use App\Models\User;

/**
 * Order access: POS is scoped to the user's open shift, Back Office
 * monitoring and void are admin/manager only.
 */
class OrderPolicy
{
    public function quote(User $user): bool
    {
        return $this->canUsePos($user);
    }

    public function create(User $user): bool
    {
        return $this->canUsePos($user);
    }

    public function viewAnyPos(User $user): bool
    {
        return $this->canUsePos($user);
    }

    public function viewPos(User $user, Order $order): bool
    {
        if ($this->canMonitor($user)) {
            return true;
        }

        return $this->ownsOpenShiftOrder($user, $order);
    }

    public function viewAnyBackOffice(User $user): bool
    {
        return $this->canMonitor($user);
    }

    public function viewBackOffice(User $user, Order $order): bool
    {
        return $this->canMonitor($user);
    }

    public function void(User $user, Order $order): bool
    {
        return $this->canMonitor($user);
    }

    /**
     * A cashier only reads orders of their currently open shift.
     */
    private function ownsOpenShiftOrder(User $user, Order $order): bool
    {
        $shift = $order->cashierShift;

        return $shift instanceof CashierShift
            && $shift->user_id === $user->id
            && $shift->status === CashierShift::STATUS_OPEN;
    }

    private function canMonitor(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    private function canUsePos(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Cashier], true);
    }
}
