<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ProductVariant;
use Illuminate\Http\Request;

/**
 * Variant as seen by the inventory role.
 *
 * This is a separate view, not the standard variant resource with keys
 * removed: `default_price` and the outlet `price` are never part of the
 * payload, nor is any valuation-derived field.
 *
 * `outlet_settings` is an empty list when the variant has no row for the
 * current outlet. That state means unassigned, and `effectively_available` is
 * false - there is no fallback to `default_price`.
 *
 * @mixin ProductVariant
 */
class ProductVariantInventoryResource extends ProductVariantResource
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
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'effectively_available' => $this->effectivelyAvailable(),
            'outlet_settings' => OutletProductVariantInventoryResource::collection($this->whenLoaded('outletSettings')),
            'sort_order' => $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
