<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\SalesChannel\ChannelPriceResult;
use App\Models\OutletProductVariant;
use App\Models\OutletVariantChannelPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One matrix row: the outlet variant plus its price on the requested channel.
 *
 * The service attaches two pseudo relations before serialization:
 * `channelPriceRow` (nullable) and `priceResolution` (ChannelPriceResult).
 *
 * @mixin OutletProductVariant
 *
 * @property-read OutletVariantChannelPrice|null $channelPriceRow
 * @property-read ChannelPriceResult $priceResolution
 */
class ChannelVariantPriceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_variant_id' => $this->product_variant_id,
            'variant_name' => $this->productVariant->name,
            'sku' => $this->productVariant->sku,
            'product_id' => $this->productVariant->product_id,
            'product_name' => $this->productVariant->product?->name,
            'outlet_price' => $this->price,
            'outlet_available' => $this->is_available,
            'outlet_unavailable_reason' => $this->unavailable_reason,
            'channel_price' => $this->channelPriceRow?->price,
            'channel_available' => $this->channelPriceRow?->is_available_on_channel,
            'channel_unavailable_reason' => $this->channelPriceRow?->unavailable_reason,
            'channel_price_version' => $this->channelPriceRow?->version,
            'status' => $this->priceResolution->status,
        ];
    }
}
