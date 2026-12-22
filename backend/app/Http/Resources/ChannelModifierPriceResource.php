<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\SalesChannel\ChannelPriceResult;
use App\Models\OutletModifierChannelPrice;
use App\Models\OutletModifierOption;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One modifier matrix row: the outlet option plus its price on the requested
 * channel. The service attaches `channelPriceRow` and `priceResolution`.
 *
 * @mixin OutletModifierOption
 *
 * @property-read OutletModifierChannelPrice|null $channelPriceRow
 * @property-read ChannelPriceResult $priceResolution
 */
class ChannelModifierPriceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'modifier_option_id' => $this->modifier_option_id,
            'option_name' => $this->modifierOption->name,
            'modifier_group_id' => $this->modifierOption->modifier_group_id,
            'modifier_group_name' => $this->modifierOption->modifierGroup?->name,
            'outlet_price_delta' => $this->price_delta,
            'outlet_available' => $this->is_available,
            'outlet_unavailable_reason' => $this->unavailable_reason,
            'channel_price_delta' => $this->channelPriceRow?->price_delta,
            'channel_available' => $this->channelPriceRow?->is_available_on_channel,
            'channel_unavailable_reason' => $this->channelPriceRow?->unavailable_reason,
            'channel_price_version' => $this->channelPriceRow?->version,
            'status' => $this->priceResolution->status,
        ];
    }
}
