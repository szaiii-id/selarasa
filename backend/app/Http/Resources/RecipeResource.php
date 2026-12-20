<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\RecipeDetailResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recipe detail with the active outlet's HPP and margin summary.
 *
 * @mixin RecipeDetailResult
 */
class RecipeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RecipeDetailResult $detail */
        $detail = $this->resource;

        return [
            'product_id' => $detail->productId,
            'product_name' => $detail->productName,
            'variant_id' => $detail->variantId,
            'variant_sku' => $detail->variantSku,
            'variant_name' => $detail->variantName,
            'stock_mode' => $detail->stockMode,
            'recipe_version' => $detail->recipeVersion,
            'outlet_code' => $detail->outletCode,
            'items' => RecipeItemResource::collection($detail->items),
            'summary' => [
                'cost_status' => $detail->summary->costStatus,
                'margin_status' => $detail->summary->marginStatus,
                'target_food_cost_percent' => $detail->summary->targetFoodCostPercent,
                'total_hpp' => $detail->summary->totalHpp,
                'known_hpp_subtotal' => $detail->summary->knownHppSubtotal,
                'uncosted_materials' => $detail->summary->uncostedMaterials,
                'outlet_price' => $detail->summary->price,
                'gross_margin' => $detail->summary->grossMargin,
                'food_cost_percent' => $detail->summary->foodCostPercent,
            ],
        ];
    }
}
