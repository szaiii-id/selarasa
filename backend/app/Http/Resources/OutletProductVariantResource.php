<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OutletProductVariant */
class OutletProductVariantResource extends JsonResource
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
            'price' => $this->price,
            'is_available' => $this->is_available,
            'unavailable_reason' => $this->unavailable_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
