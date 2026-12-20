<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletProductVariant;
use Illuminate\Http\Request;

/**
 * Outlet settings as seen by the inventory role.
 *
 * The price is deliberately absent: inventory may read the catalog but never
 * receives `price`, `default_price` or a valuation-derived field. Availability
 * stays visible because it is operational data, not money.
 *
 * A variant with no row for the current outlet is rendered by the parent
 * variant resource as an empty `outlet_settings` list (unassigned), never with
 * a fallback price.
 *
 * @mixin OutletProductVariant
 */
class OutletProductVariantInventoryResource extends OutletProductVariantResource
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
            'outlet_id' => $this->outlet_id,
            'product_variant_id' => $this->product_variant_id,
            'is_available' => $this->is_available,
            'unavailable_reason' => $this->unavailable_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
