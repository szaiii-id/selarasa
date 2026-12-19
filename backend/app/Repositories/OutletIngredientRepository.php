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
