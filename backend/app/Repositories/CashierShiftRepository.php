<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Models\CashierShift;
use App\Models\CashierShiftHandover;
use App\Models\OpenBill;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

class CashierShiftRepository implements CashierShiftRepositoryInterface
{
    /**
     * Find an open shift session for a specific user.
     */
    public function findOpenShiftByUser(string $userId): ?CashierShift
    {
        return CashierShift::forUser($userId)
            ->open()
            ->withCount(['openBills as open_bills_count' => fn ($query) => $query->where('status', OpenBill::STATUS_OPEN)])
            ->latest('started_at')
            ->first();
    }

    /**
     * Find any currently open shift by its ID.
     */
    public function findOpenShiftById(int $id): ?CashierShift
    {
        return CashierShift::open()->find($id);
    }

    /**
     * Get paginated shift history with optional filters.
     */
    public function paginateHistory(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $query = CashierShift::with([
            'user',
            'shift',
            'closedByUser',
            'handovers.fromUser',
            'handovers.toUser',
        ]);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['outlet_id'])) {
            $query->where('outlet_id', $filters['outlet_id']);
        }

        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        // Range comparisons instead of whereDate() so the started_at index can be used.
        if (! empty($filters['date'])) {
            $date = Carbon::parse($filters['date']);

            $query->where('started_at', '>=', $date->copy()->startOfDay())
                ->where('started_at', '<=', $date->copy()->endOfDay());
        } elseif (empty($filters['date_from']) && empty($filters['date_to'])) {
            $query->where('started_at', '>=', now()->subDays(7));
        }

        if (! empty($filters['date_from'])) {
            $query->where('started_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }

        if (! empty($filters['date_to'])) {
            $query->where('started_at', '<', Carbon::parse($filters['date_to'])->addDay()->startOfDay());
        }

        return $query->latest('started_at')->paginate($perPage);
    }

    /**
     * Start/Open a new shift session.
     */
    public function create(array $data): CashierShift
    {
        return CashierShift::create($data);
    }

    /**
     * Close or update an existing shift session.
     */
    public function update(CashierShift $cashierShift, array $data): bool
    {
        return $cashierShift->update($data);
    }

    /**
     * Create a new handover record for a shift session.
     */
    public function createHandoverRecord(array $data): void
    {
        CashierShiftHandover::create($data);
    }

    /**
     * Find an open shift by its ID and lock it for update.
     */
    public function findOpenShiftByIdWithLock(int $id): ?CashierShift
    {
        return CashierShift::where('id', $id)->lockForUpdate()->first();
    }

    public function findByIdWithLock(int $id): ?CashierShift
    {
        return CashierShift::where('id', $id)->lockForUpdate()->first();
    }

    public function findById(int $id): ?CashierShift
    {
        return CashierShift::with(['user', 'shift', 'handovers', 'reconciliation'])
            ->find($id);
    }
}
