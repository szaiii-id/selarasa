<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\ModifierOption;
use App\Models\OutletCatalogSetting;
use App\Models\OutletProductVariant;
use App\Models\ProductModifierGroup;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads the simulator needs: the selected options with their group and
 * outlet settings, the product's attachments, the active outlet's variant
 * price and food-cost target, and the materials of the final composition.
 */
interface ModifierSimulationRepositoryInterface
{
    /**
     * @param  list<int>  $optionIds
     * @return Collection<int, ModifierOption>
     */
    public function loadOptions(array $optionIds): Collection;

    /**
     * @return Collection<int, ProductModifierGroup>
     */
    public function attachmentsForProduct(int $productId): Collection;

    public function findOutletVariant(int $outletId, int $variantId): ?OutletProductVariant;

    public function findOutletCatalogSetting(int $outletId): ?OutletCatalogSetting;

    /**
     * @param  list<int>  $materialIds
     * @return Collection<int, RawMaterial>
     */
    public function loadMaterials(array $materialIds): Collection;
}
