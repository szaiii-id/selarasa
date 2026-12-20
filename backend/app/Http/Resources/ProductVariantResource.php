<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Variant with template price and the current outlet's settings.
 *
 * `outlet_settings` holds at most the row of the outlet resolved by
 * OutletContext. An empty list means the variant is unassigned at that
 * outlet: `effectively_available` is false and there is no fallback to
 * `default_price`.
 *
 * @mixin ProductVariant
 */
class ProductVariantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'name' => $this->name,
            'sku' => $this->sku,
            'default_price' => $this->default_price,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'effectively_available' => $this->effectivelyAvailable(),
            'outlet_settings' => OutletProductVariantResource::collection($this->whenLoaded('outletSettings')),
            'sort_order' => $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
