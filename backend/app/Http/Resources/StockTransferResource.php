<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\StockTransfer;
use App\Models\StockTransferEvent;
use App\Models\StockTransferItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockTransfer */
class StockTransferResource extends JsonResource
{
    private const INVENTORY_EVENT_KEYS = [
        'source_outlet_id',
        'destination_outlet_id',
        'item_count',
        'shortage_item_count',
        'reason',
        'version',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $request->user()?->roleValue();
        $canViewValuation = in_array($role, [Role::Admin->value, Role::Manager->value], true);

        $ageHours = null;
        if ($this->status === StockTransfer::STATUS_IN_TRANSIT && $this->dispatched_at !== null) {
            $ageHours = round(max(0, $this->dispatched_at->diffInMinutes(now(), false) / 60), 2);
        }

        $items = $this->whenLoaded('items', fn () => $this->items->map(
            function (StockTransferItem $item) use ($canViewValuation): array {
                $row = [
                    'id' => (int) $item->id,
                    'stock_transfer_id' => (int) $item->stock_transfer_id,
                    'raw_material_id' => (int) $item->raw_material_id,
                    'base_unit_id' => $item->base_unit_id,
                    'base_unit' => $item->relationLoaded('baseUnit') && $item->baseUnit !== null
                        ? ['id' => $item->baseUnit->id, 'code' => $item->baseUnit->code, 'name' => $item->baseUnit->name]
                        : null,
                    'sent_qty' => $item->sent_qty,
                    'input_unit_id' => $item->input_unit_id,
                    'input_qty' => $item->input_qty,
                    'received_qty' => $item->received_qty,
                    'shortage_qty' => $item->shortage_qty,
                    'discrepancy_reason' => $item->discrepancy_reason,
                    'out_movement_id' => $item->out_movement_id,
                    'in_movement_id' => $item->in_movement_id,
                    'return_movement_id' => $item->return_movement_id,
                    'raw_material' => $item->relationLoaded('rawMaterial') && $item->rawMaterial !== null
                        ? [
                            'id' => $item->rawMaterial->id,
                            'sku' => $item->rawMaterial->sku,
                            'name' => $item->rawMaterial->name,
                            'base_unit_id' => $item->rawMaterial->base_unit_id,
                            'is_active' => (bool) $item->rawMaterial->is_active,
                            'is_deleted' => $item->rawMaterial->trashed(),
                        ]
                        : null,
                ];

                if ($canViewValuation) {
                    $row['unit_cost_snapshot'] = $item->unit_cost_snapshot;
                    $row['line_value'] = $item->line_value;
                    $row['received_value'] = $item->received_value;
                    $row['discrepancy_value'] = $item->discrepancy_value;
                    $row['is_unvalued'] = (bool) $item->is_unvalued;
                    $row['cost_source'] = $item->cost_source;
                }

                return $row;
            }
        )->all());

        return [
            'id' => (int) $this->id,
            'transfer_number' => $this->transfer_number,
            'source_outlet_id' => (int) $this->source_outlet_id,
            'destination_outlet_id' => (int) $this->destination_outlet_id,
            'source_outlet' => $this->whenLoaded('sourceOutlet', fn () => $this->sourceOutlet === null ? null : [
                'id' => $this->sourceOutlet->id,
                'code' => $this->sourceOutlet->code,
                'name' => $this->sourceOutlet->name,
                'timezone' => $this->sourceOutlet->timezone,
            ]),
            'destination_outlet' => $this->whenLoaded('destinationOutlet', fn () => $this->destinationOutlet === null ? null : [
                'id' => $this->destinationOutlet->id,
                'code' => $this->destinationOutlet->code,
                'name' => $this->destinationOutlet->name,
                'timezone' => $this->destinationOutlet->timezone,
            ]),
            'status' => $this->status,
            'discrepancy_resolution' => $this->discrepancy_resolution,
            'notes' => $this->notes,
            'discrepancy_notes' => $this->discrepancy_notes,
            'cancel_reason' => $this->cancel_reason,
            'created_by' => $this->created_by,
            'dispatched_by' => $this->dispatched_by,
            'dispatched_at' => $this->dispatched_at?->toIso8601String(),
            'received_by' => $this->received_by,
            'received_at' => $this->received_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'version' => (int) $this->version,
            'in_transit_age_hours' => $ageHours,
            'is_overdue_24h' => $ageHours !== null && $ageHours > 24,
            'is_critical_48h' => $ageHours !== null && $ageHours > 48,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'items' => $items,
            'events' => $this->whenLoaded('events', fn () => $this->events->map(
                function (StockTransferEvent $event) use ($canViewValuation): array {
                    $payload = $event->payload ?? [];

                    if (! $canViewValuation) {
                        $payload = array_intersect_key($payload, array_flip(self::INVENTORY_EVENT_KEYS));
                    }

                    return [
                        'id' => (int) $event->id,
                        'stock_transfer_id' => (int) $event->stock_transfer_id,
                        'event_type' => $event->event_type,
                        'actor_id' => $event->actor_id,
                        'actor' => $event->relationLoaded('actor') && $event->actor !== null
                            ? ['id' => $event->actor->id, 'name' => $event->actor->name]
                            : null,
                        'payload' => $payload,
                        'created_at' => $event->created_at->toIso8601String(),
                    ];
                }
            )->all()),
        ];
    }
}
