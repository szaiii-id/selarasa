<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ModifierSimulationRepositoryInterface;
use App\Models\ModifierOption;
use App\Models\OutletCatalogSetting;
use App\Models\OutletProductVariant;
use App\Models\ProductModifierGroup;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Collection;

/**
 * Batch reads for the modifier simulator. Every list is eager loaded so the
 * query count does not grow with the number of selected options.
 */
class ModifierSimulationRepository implements ModifierSimulationRepositoryInterface
{
    public function loadOptions(array $optionIds): Collection
    {
        if ($optionIds === []) {
            return new Collection;
        }

        return ModifierOption::query()
            ->with(['modifierGroup', 'outletSettings'])
            ->whereIn('id', $optionIds)
            ->orderBy('id')
            ->get();
    }

    public function attachmentsForProduct(int $productId): Collection
    {
        return ProductModifierGroup::query()
            ->where('product_id', $productId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function findOutletVariant(int $outletId, int $variantId): ?OutletProductVariant
    {
        return OutletProductVariant::query()
            ->where('outlet_id', $outletId)
            ->where('product_variant_id', $variantId)
            ->first();
    }

    public function findOutletCatalogSetting(int $outletId): ?OutletCatalogSetting
    {
        return OutletCatalogSetting::query()
            ->where('outlet_id', $outletId)
            ->first();
    }

    public function loadMaterials(array $materialIds): Collection
    {
        if ($materialIds === []) {
            return new Collection;
        }

        return RawMaterial::query()
            ->with('baseUnit')
            ->whereIn('id', $materialIds)
            ->get()
            ->keyBy('id');
    }
}
