<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Outlet;
use App\Models\OutletIngredient;
use App\Models\RawMaterial;

interface OutletIngredientRepositoryInterface
{
    /**
     * Balance of a material at an outlet, if it exists.
     */
    public function find(int $outletId, int $rawMaterialId): ?OutletIngredient;

    /**
     * Balance row locked with SELECT ... FOR UPDATE, created from the legacy
     * material columns when it does not exist yet.
     */
    public function lockOrCreate(Outlet $outlet, RawMaterial $material): OutletIngredient;

    /**
     * Same as lockOrCreate without the lock (read-only callers).
     */
    public function ensure(Outlet $outlet, RawMaterial $material): OutletIngredient;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(OutletIngredient $balance, array $attributes): bool;

    /**
     * Aggregated valuation of one outlet.
     *
     * @return array{total_inventory_value: string, materials_count: int, needs_cost_baseline_count: int}
     */
    public function valuationSummary(Outlet $outlet): array;
}
