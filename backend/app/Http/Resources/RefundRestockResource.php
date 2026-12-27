<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\RefundRestockEvent;
use App\Models\RefundRestockItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Refund restock queue row (PRD-SR-PAY-002 §6.2, §7).
 *
 * Material cost snapshots are stripped for the inventory role.
 *
 * @mixin RefundRestockItem
 */
class RefundRestockResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $role = $request->user()?->roleValue();
        $canViewCost = in_array($role, [Role::Admin->value, Role::Manager->value], true);

        $snapshots = array_map(function (array $snapshot) use ($canViewCost): array {
            $base = [
                'raw_material_id' => (int) ($snapshot['raw_material_id'] ?? 0),
                'qty_base' => (string) ($snapshot['qty_base'] ?? '0'),
                'stock_movement_id' => $snapshot['stock_movement_id'] ?? null,
            ];

            if ($canViewCost) {
                $base['unit_cost_snapshot'] = $snapshot['unit_cost_snapshot'] ?? null;
                $base['total_cost'] = $snapshot['total_cost'] ?? null;
            }

            return $base;
        }, array_values(array_filter((array) $this->material_snapshots, 'is_array')));

        return [
            'id' => $this->id,
            'outlet_id' => $this->outlet_id,
            'order_id' => $this->order_id,
            'order_item_id' => $this->order_item_id,
            'refund_id' => $this->refund_id,
            'restock_qty' => $this->restock_qty,
            'status' => $this->status,
            'deferred_reason' => $this->deferred_reason,
            'material_snapshots' => $snapshots,
            'requested_by' => $this->requested_by,
            'posted_at' => $this->posted_at?->toIso8601String(),
            'resolved_by' => $this->resolved_by,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolution_note' => $this->resolution_note,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'order' => $this->whenLoaded('order', fn (): ?array => $this->order === null ? null : [
                'id' => $this->order->id,
                'order_number' => $this->order->order_number,
                'status' => $this->order->status,
            ]),
            'order_item' => $this->whenLoaded('orderItem', fn (): ?array => $this->orderItem === null ? null : [
                'id' => $this->orderItem->id,
                'product_name' => $this->orderItem->product_name_snapshot,
                'variant_name' => $this->orderItem->variant_name_snapshot,
                'quantity' => (int) $this->orderItem->quantity,
            ]),
            'refund' => $this->whenLoaded('refund', fn (): ?array => $this->refund === null ? null : [
                'id' => $this->refund->id,
                'uuid' => $this->refund->uuid,
                'status' => $this->refund->status,
                'provider' => $this->refund->provider,
                'payment_method' => $this->refund->provider === 'manual' ? 'manual' : 'qris',
            ]),
            'events' => $this->whenLoaded('events', fn (): array => $this->events
                ->map(static fn (RefundRestockEvent $event): array => [
                    'id' => $event->id,
                    'event_type' => $event->event_type,
                    'actor_id' => $event->actor_id,
                    'payload' => $event->payload,
                    'created_at' => $event->created_at->toIso8601String(),
                ])
                ->all()),
        ];
    }
}
