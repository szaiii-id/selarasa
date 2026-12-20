<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\OutletIngredientRepositoryInterface;
use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;

class OutletIngredientRepository implements OutletIngredientRepositoryInterface
{
    public function __construct(
        protected OutletIngredient $model
    ) {}

    public function find(int $outletId, int $rawMaterialId): ?OutletIngredient
    {
        return $this->model->newQuery()
            ->where('outlet_id', $outletId)
            ->where('raw_material_id', $rawMaterialId)
            ->first();
    }

    public function lockOrCreate(Outlet $outlet, RawMaterial $material): OutletIngredient
    {
        $balance = $this->model->newQuery()
            ->where('outlet_id', $outlet->id)
            ->where('raw_material_id', $material->id)
            ->lockForUpdate()
            ->first();

        return $balance ?? $this->createFromMaterial($outlet, $material);
    }

    public function ensure(Outlet $outlet, RawMaterial $material): OutletIngredient
    {
        return $this->find($outlet->id, $material->id)
            ?? $this->createFromMaterial($outlet, $material);
    }

    public function update(OutletIngredient $balance, array $attributes): bool
    {
        return $balance->update($attributes);
    }

    /**
     * Aggregated valuation of one outlet.
     *
     * @return array{total_inventory_value: string, materials_count: int, needs_cost_baseline_count: int}
     */
    public function valuationSummary(Outlet $outlet): array
    {
        $row = (array) $this->model->newQuery()
            ->where('outlet_id', $outlet->id)
            ->selectRaw('COUNT(*) AS materials_count')
            ->selectRaw('COALESCE(SUM(inventory_value), 0) AS total_inventory_value')
            ->selectRaw('COUNT(*) FILTER (WHERE needs_cost_baseline) AS needs_cost_baseline_count')
            ->toBase()
            ->first();

        return [
            'total_inventory_value' => (string) ($row['total_inventory_value'] ?? '0'),
            'materials_count' => (int) ($row['materials_count'] ?? 0),
            'needs_cost_baseline_count' => (int) ($row['needs_cost_baseline_count'] ?? 0),
        ];
    }

    /**
     * Seed a missing balance from the legacy material columns. Existing stock
     * has no cost history yet, so it is flagged as needing a baseline.
     */
    private function createFromMaterial(Outlet $outlet, RawMaterial $material): OutletIngredient
    {
        $stock = (string) $material->current_stock;

        return $this->model->newQuery()->create([
            'outlet_id' => $outlet->id,
            'raw_material_id' => $material->id,
            'stock_qty' => $stock,
            'minimum_stock' => (string) $material->minimum_stock,
            'wac_unit_cost' => '0',
            'inventory_value' => '0',
            'needs_cost_baseline' => bccomp($stock, '0', 4) > 0,
        ]);
    }
}
