<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Outlet;
use App\Models\User;

/**
 * Centralised outlet access policy (PRD-SR-MLT-001).
 *
 * Admins always have global access; other roles require an active
 * assignment in `user_outlets`.
 */
final class OutletAccessService
{
    public function hasAccess(User $user, int $outletId, bool $requireActive = true): bool
    {
        if ($user->roleValue() === 'admin') {
            return true;
        }

        $assignment = $user->userOutlets()
            ->where('outlet_id', $outletId)
            ->first();

        if ($assignment === null) {
            return false;
        }

        if ($requireActive) {
            $outlet = Outlet::query()->find($outletId);

            if ($outlet === null || ! $outlet->is_active) {
                return false;
            }
        }

        return true;
    }

    public function accessibleOutletIds(User $user, bool $activeOnly = true): array
    {
        if ($user->roleValue() === 'admin') {
            $query = Outlet::query();

            if ($activeOnly) {
                $query->where('is_active', true);
            }

            return $query->orderBy('code')->pluck('id')->all();
        }

        $query = $user->userOutlets()->with('outlet');

        if ($activeOnly) {
            $query->whereHas('outlet', fn ($q) => $q->where('is_active', true));
        }

        return $query->pluck('outlet_id')->all();
    }

    public function defaultOutletId(User $user): ?int
    {
        if ($user->roleValue() === 'admin') {
            $id = Outlet::query()->where('code', Outlet::DEFAULT_CODE)->value('id');

            if ($id !== null) {
                return (int) $id;
            }

            return Outlet::query()->where('is_active', true)->orderBy('code')->value('id');
        }

        $primary = $user->userOutlets()
            ->where('is_primary', true)
            ->whereHas('outlet', fn ($q) => $q->where('is_active', true))
            ->value('outlet_id');

        if ($primary !== null) {
            return (int) $primary;
        }

        return $user->userOutlets()
            ->whereHas('outlet', fn ($q) => $q->where('is_active', true))
            ->orderBy('outlet_id')
            ->value('outlet_id');
    }
}
