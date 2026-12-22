<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutletVariantChannelPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OutletVariantChannelPrice */
class VariantChannelPriceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'product_variant_id' => $this->product_variant_id,
            'sales_channel_id' => $this->sales_channel_id,
            'price' => $this->price,
            'is_available_on_channel' => $this->is_available_on_channel,
            'unavailable_reason' => $this->unavailable_reason,
            'version' => $this->version,
            'updated_by' => $this->updated_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
