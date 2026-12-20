<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;

/**
 * Product detail as seen by the inventory role.
 *
 * The nested variants use ProductVariantInventoryResource, so neither
 * `default_price` nor the outlet `price` can leak through the detail view.
 *
 * @mixin Product
 */
class ProductDetailInventoryResource extends ProductDetailResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'variants' => ProductVariantInventoryResource::collection($this->whenLoaded('variants')),
        ]);
    }
}
