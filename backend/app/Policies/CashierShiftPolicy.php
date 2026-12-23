<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\CashierShift;
use App\Models\User;

class CashierShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canMonitor($user);
    }

    public function view(User $user, CashierShift $cashierShift): bool
    {
        return $this->canMonitor($user) || $cashierShift->user_id === $user->id;
    }

    public function start(User $user): bool
    {
        return $this->canUsePos($user);
    }

    public function close(User $user, CashierShift $cashierShift): bool
    {
        return $this->canUsePos($user);
    }

    public function handover(User $user, CashierShift $cashierShift): bool
    {
        return $this->canUsePos($user);
    }

    public function viewCurrent(User $user): bool
    {
        return $this->canUsePos($user);
    }

    public function forceClose(User $user, CashierShift $cashierShift): bool
    {
        return $this->canMonitor($user);
    }

    public function reconcile(User $user, CashierShift $cashierShift): bool
    {
        return $this->canMonitor($user);
    }

    public function recordCashMovement(User $user, CashierShift $cashierShift): bool
    {
        return $this->canUsePos($user)
            && ($this->canMonitor($user) || $cashierShift->user_id === $user->id);
    }

    public function viewXReport(User $user, CashierShift $cashierShift): bool
    {
        return $this->canUsePos($user)
            && ($this->canMonitor($user) || $cashierShift->user_id === $user->id);
    }

    public function viewZReport(User $user, CashierShift $cashierShift): bool
    {
        return $this->canUsePos($user)
            && ($this->canMonitor($user) || $cashierShift->user_id === $user->id);
    }

    public function closingNote(User $user, CashierShift $cashierShift): bool
    {
        return $this->canUsePos($user)
            && ($this->canMonitor($user) || $cashierShift->user_id === $user->id);
    }

    public function viewSettings(User $user): bool
    {
        return $this->canMonitor($user);
    }

    public function updateSettings(User $user): bool
    {
        return $user->role === Role::Admin;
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
