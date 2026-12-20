<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\RecipeOverviewRow;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recipe overview as seen by the inventory role.
 *
 * Composition stays readable, but the payload carries no cost, price or
 * margin: no WAC, line HPP, total HPP, known subtotal, outlet price, gross
 * margin, food cost, cost status or margin status. Nested lines use
 * RecipeItemInventoryResource for the same reason. It extends JsonResource
 * directly (not RecipeOverviewResource) so nothing of the costed payload can
 * leak in through inheritance.
 *
 * @mixin RecipeOverviewRow
 */
class RecipeOverviewInventoryResource extends JsonResource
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
            'items' => RecipeItemInventoryResource::collection($detail->items),
        ];
    }
}
