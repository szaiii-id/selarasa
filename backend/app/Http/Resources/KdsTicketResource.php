<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\KdsTicket;
use App\Models\KdsTicketItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin KdsTicket */
class KdsTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $elapsed = $this->created_at !== null
            ? max(0, now()->getTimestamp() - $this->created_at->getTimestamp())
            : 0;
        $hasPendingVoid = $this->relationLoaded('items')
            ? $this->items->contains(fn (KdsTicketItem $item): bool => $item->hasPendingVoid())
            : false;

        return [
            'id' => (int) $this->id,
            'outlet_id' => (int) $this->outlet_id,
            'station_id' => (int) $this->station_id,
            'station' => $this->whenLoaded('station', fn (): ?array => $this->station === null ? null : [
                'id' => (int) $this->station->id,
                'code' => $this->station->code,
                'name' => $this->station->name,
                'role' => $this->station->role,
                'warning_minutes' => (int) $this->station->warning_minutes,
                'overdue_minutes' => (int) $this->station->overdue_minutes,
                'recall_window_minutes' => (int) $this->station->recall_window_minutes,
                'sound_enabled' => (bool) $this->station->sound_enabled,
            ]),
            'source_type' => $this->source_type,
            'source_group_key' => $this->source_group_key,
            'is_self_order' => (bool) ($this->is_self_order ?? false),
            'open_bill_id' => $this->open_bill_id === null ? null : (int) $this->open_bill_id,
            'order_id' => $this->order_id === null ? null : (int) $this->order_id,
            'round_no' => $this->round_no === null ? null : (int) $this->round_no,
            'ticket_number' => $this->ticket_number,
            'table_label' => $this->table_label,
            'guest_label' => $this->guest_label,
            'channel_name' => $this->channel_name,
            'status' => $this->status,
            'recalled_count' => (int) $this->recalled_count,
            'started_at' => $this->started_at?->toIso8601String(),
            'ready_at' => $this->ready_at?->toIso8601String(),
            'bumped_at' => $this->bumped_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'recalled_at' => $this->recalled_at?->toIso8601String(),
            'bumped_by' => $this->bumped_by,
            'version' => (int) $this->version,
            'elapsed_seconds' => $elapsed,
            'has_void_pending_ack' => $hasPendingVoid,
            'items' => $this->whenLoaded(
                'items',
                fn (): array => KdsTicketItemResource::collection($this->items)->resolve($request),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
