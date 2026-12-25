<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\Models\OpenBill;
use App\Models\OpenBillGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Open bill group / table occupancy lifecycle (PRD-SR-OBL-002 Slice 1).
 *
 * Lock order: dining_tables -> open_bill_groups -> open_bills. Callers lock
 * the table first when changing occupancy, then lock the group before the
 * bill rows.
 */
final class OpenBillGroupService
{
    public function create(int $outletId, ?int $diningTableId): OpenBillGroup
    {
        return OpenBillGroup::query()->create([
            'outlet_id' => $outletId,
            'dining_table_id' => $diningTableId,
            'closed_at' => null,
            'version' => 0,
        ]);
    }

    public function hasActiveForTable(int $diningTableId, ?int $exceptGroupId = null): bool
    {
        return OpenBillGroup::query()
            ->where('dining_table_id', $diningTableId)
            ->whereNull('closed_at')
            ->when(
                $exceptGroupId !== null,
                fn ($query) => $query->where('id', '!=', $exceptGroupId),
            )
            ->exists();
    }

    public function lock(int $groupId): OpenBillGroup
    {
        return OpenBillGroup::query()
            ->whereKey($groupId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  list<int>  $groupIds
     * @return Collection<int, OpenBillGroup>
     */
    public function lockMany(array $groupIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $groupIds)));
        sort($ids, SORT_NUMERIC);

        return OpenBillGroup::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Closes the group when no bill with status open remains. Idempotent and
     * safe to call after the caller already holds the group row lock.
     */
    public function closeIfNoOpenBills(int $groupId): void
    {
        $group = $this->lock($groupId);

        if ($group->closed_at !== null) {
            return;
        }

        $hasOpenBill = OpenBill::query()
            ->where('split_group_id', $group->id)
            ->where('status', OpenBill::STATUS_OPEN)
            ->exists();

        if ($hasOpenBill) {
            return;
        }

        $group->update([
            'closed_at' => now(),
            'version' => (int) $group->version + 1,
        ]);
    }

    public function moveToTable(OpenBillGroup $group, ?int $diningTableId): void
    {
        if ($group->dining_table_id === $diningTableId) {
            return;
        }

        $group->update([
            'dining_table_id' => $diningTableId,
            'version' => (int) $group->version + 1,
        ]);
    }

    /**
     * Re-checks the fresh locked rows belong together before mutating them.
     */
    public function assertBillMatchesGroup(OpenBillGroup $group, OpenBill $bill): void
    {
        if ((int) $bill->split_group_id !== (int) $group->id) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$bill->id]);
        }

        // Terminal bills keep their historical table after the remaining
        // open sibling moves the group to another table.
        if ($bill->isOpen()
            && (int) ($bill->dining_table_id ?? 0) !== (int) ($group->dining_table_id ?? 0)) {
            throw (new ModelNotFoundException)->setModel(OpenBill::class, [$bill->id]);
        }
    }
}
