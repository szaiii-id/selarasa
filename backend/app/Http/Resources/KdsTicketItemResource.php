<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\KdsTicketItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin KdsTicketItem */
class KdsTicketItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'kds_ticket_id' => (int) $this->kds_ticket_id,
            'open_bill_item_id' => $this->open_bill_item_id === null ? null : (int) $this->open_bill_item_id,
            'order_item_id' => $this->order_item_id === null ? null : (int) $this->order_item_id,
            'product_name' => $this->product_name_snapshot,
            'variant_name' => $this->variant_snapshot,
            'modifiers' => $this->modifiers_snapshot ?? [],
            'quantity' => (int) $this->quantity,
            'voided_qty' => (int) $this->voided_qty,
            'acked_void_qty' => (int) $this->acked_void_qty,
            'active_qty' => $this->activeQty(),
            'notes' => $this->notes,
            'status' => $this->status,
            'started_at' => $this->started_at?->toIso8601String(),
            'ready_at' => $this->ready_at?->toIso8601String(),
            'last_void_reason' => $this->last_void_reason,
            'last_void_by_name' => $this->last_void_by_name,
            'last_void_at' => $this->last_void_at?->toIso8601String(),
        ];
    }
}
