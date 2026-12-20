<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Recipe\RecipeDetailResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recipe detail as seen by the inventory role.
 *
 * The composition stays readable, but the payload carries no cost, price or
 * margin: no WAC, line HPP, total HPP, outlet price, gross margin, food cost,
 * cost status or margin status. The nested lines use
 * RecipeItemInventoryResource for the same reason. It extends JsonResource
 * directly (not RecipeResource) so nothing of the costed payload can leak in
 * through inheritance.
 *
 * @mixin RecipeDetailResult
 */
class RecipeInventoryResource extends JsonResource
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
            'items' => RecipeItemInventoryResource::collection($detail->items),
        ];
    }
}
