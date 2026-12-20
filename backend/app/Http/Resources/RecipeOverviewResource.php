<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\RecipeOverviewRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One recipe overview row with its HPP and margin summary.
 *
 * @mixin RecipeOverviewRow
 */
class RecipeOverviewResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var RecipeOverviewRow $row */
        $row = $this->resource;
        $detail = $row->detail;
        $product = $row->variant->product;

        return [
            'product_id' => $detail->productId,
            'product_name' => $detail->productName,
            'product_sku' => $product->sku,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'variant_id' => $detail->variantId,
            'variant_sku' => $detail->variantSku,
            'variant_name' => $detail->variantName,
            'is_active' => (bool) $row->variant->is_active,
            'stock_mode' => $detail->stockMode,
            'recipe_version' => $detail->recipeVersion,
            'has_recipe' => $row->hasRecipe,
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
