<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\Exceptions\ShiftVersionConflictException;
use App\Models\DiningArea;
use App\Models\DiningTable;
use App\Models\OpenBill;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Back Office master data for dining areas and tables.
 */
final class DiningMasterService
{
    public function __construct(private readonly OutletContext $outletContext) {}

    /**
     * @return Collection<int, DiningArea>
     */
    public function areas(): Collection
    {
        return DiningArea::query()
            ->where('outlet_id', $this->outletContext->id())
            ->with(['tables' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createArea(array $data): DiningArea
    {
        return DiningArea::query()->create([
            'outlet_id' => $this->outletContext->id(),
            'name' => trim((string) $data['name']),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'version' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateArea(DiningArea $area, array $data): DiningArea
    {
        $this->assertArea($area);

        return DB::transaction(function () use ($area, $data): DiningArea {
            $locked = DiningArea::query()->whereKey($area->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->version !== (int) ($data['expected_version'] ?? $locked->version)) {
                throw ShiftVersionConflictException::make((int) $data['expected_version'], (int) $locked->version);
            }

            $willBeInactive = array_key_exists('is_active', $data) && ! (bool) $data['is_active'];

            if ($willBeInactive && DiningTable::query()->where('dining_area_id', $locked->id)->where('is_active', true)->exists()) {
                throw OpenBillConflictException::areaHasActiveTables();
            }

            $locked->update([
                'name' => isset($data['name']) ? trim((string) $data['name']) : $locked->name,
                'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : $locked->sort_order,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $locked->is_active,
                'version' => (int) $locked->version + 1,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * @return Collection<int, DiningTable>
     */
    public function tables(): Collection
    {
        return DiningTable::query()
            ->where('outlet_id', $this->outletContext->id())
            ->with('area')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createTable(array $data): DiningTable
    {
        $area = $this->areaById((int) $data['dining_area_id']);

        return DiningTable::query()->create([
            'outlet_id' => $this->outletContext->id(),
            'dining_area_id' => $area->id,
            'code' => trim((string) $data['code']),
            'name' => trim((string) $data['name']),
            'capacity' => (int) $data['capacity'],
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'version' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateTable(DiningTable $table, array $data): DiningTable
    {
        $this->assertTable($table);

        return DB::transaction(function () use ($table, $data): DiningTable {
            $locked = DiningTable::query()->whereKey($table->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->version !== (int) ($data['expected_version'] ?? $locked->version)) {
                throw ShiftVersionConflictException::make((int) $data['expected_version'], (int) $locked->version);
            }

            $willBeInactive = array_key_exists('is_active', $data) && ! (bool) $data['is_active'];

            if ($willBeInactive && OpenBill::query()->where('dining_table_id', $locked->id)->where('status', OpenBill::STATUS_OPEN)->exists()) {
                throw OpenBillConflictException::tableHasOpenBill();
            }

            if (isset($data['dining_area_id'])) {
                $this->areaById((int) $data['dining_area_id']);
            }

            $locked->update([
                'dining_area_id' => isset($data['dining_area_id']) ? (int) $data['dining_area_id'] : $locked->dining_area_id,
                'code' => isset($data['code']) ? trim((string) $data['code']) : $locked->code,
                'name' => isset($data['name']) ? trim((string) $data['name']) : $locked->name,
                'capacity' => isset($data['capacity']) ? (int) $data['capacity'] : $locked->capacity,
                'sort_order' => isset($data['sort_order']) ? (int) $data['sort_order'] : $locked->sort_order,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $locked->is_active,
                'version' => (int) $locked->version + 1,
            ]);

            return $locked->fresh('area');
        });
    }

    private function areaById(int $id): DiningArea
    {
        return DiningArea::query()
            ->where('outlet_id', $this->outletContext->id())
            ->findOrFail($id);
    }

    private function assertArea(DiningArea $area): void
    {
        if ((int) $area->outlet_id !== $this->outletContext->id()) {
            throw (new ModelNotFoundException)->setModel(DiningArea::class, [$area->id]);
        }
    }

    private function assertTable(DiningTable $table): void
    {
        if ((int) $table->outlet_id !== $this->outletContext->id()) {
            throw (new ModelNotFoundException)->setModel(DiningTable::class, [$table->id]);
        }
    }
}
