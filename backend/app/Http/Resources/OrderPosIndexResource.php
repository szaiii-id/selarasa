<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * POS order history row. Cost, commission and proceeds are never exposed.
 *
 * @mixin Order
 */
class OrderPosIndexResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'version' => $this->version,
            'channel' => [
                'id' => $this->sales_channel_id,
                'code' => $this->channel_code_snapshot,
                'name' => $this->channel_name_snapshot,
                'type' => $this->channel_type_snapshot,
            ],
            'item_count' => (int) ($this->items_count ?? 0),
            'payment_method' => $this->whenLoaded('payments', fn (): ?string => $this->payments->first()?->payment_method),
            'grand_total' => $this->grand_total,
            'completed_at' => $this->completed_at->toIso8601String(),
        ];
    }
}
