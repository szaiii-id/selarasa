<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\RecipeItemResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One recipe line as seen by the inventory role.
 *
 * This is a separate view, not the standard line with keys removed: WAC,
 * line HPP and the cost availability flag are never part of the payload.
 * It extends JsonResource directly (not RecipeItemResource) so nothing of
 * the costed payload can leak in through inheritance.
 *
 * @mixin RecipeItemResult
 */
class RecipeItemInventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RecipeItemResult $item */
        $item = $this->resource;

        return [
            'raw_material_id' => $item->rawMaterialId,
            'raw_material_name' => $item->rawMaterialName,
            'raw_material_sku' => $item->rawMaterialSku,
            'input_unit_id' => $item->inputUnitId,
            'input_unit_code' => $item->inputUnitCode,
            'net_qty' => $item->netQty,
            'base_unit_code' => $item->baseUnitCode,
            'net_qty_base' => $item->netQtyBase,
            'yield_percent' => $item->yieldPercent,
            'gross_qty_base' => $item->grossQtyBase,
            'conversion_path' => $item->conversionPath,
        ];
    }
}
