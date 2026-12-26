<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchasingEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin GoodsReceipt */
class GoodsReceiptResource extends JsonResource
{
    private const INVENTORY_EVENT_KEYS = ['version', 'item_count', 'received_base_qty', 'rejected_input_qty', 'reason', 'gr_number', 'purchase_order_id'];

    public function toArray(Request $request): array
    {
        $role = $request->user()?->roleValue();
        $canViewValuation = in_array($role, [Role::Admin->value, Role::Manager->value], true);

        $items = $this->whenLoaded('items', fn () => $this->items->map(
            function (GoodsReceiptItem $item) use ($canViewValuation): array {
                $row = [
                    'id' => (int) $item->id,
                    'goods_receipt_id' => (int) $item->goods_receipt_id,
                    'purchase_order_item_id' => (int) $item->purchase_order_item_id,
                    'raw_material_id' => (int) $item->raw_material_id,
                    'purchase_unit_id' => $item->purchase_unit_id,
                    'purchase_unit' => $item->relationLoaded('purchaseUnit') && $item->purchaseUnit !== null
                        ? ['id' => (int) $item->purchaseUnit->id, 'code' => $item->purchaseUnit->code, 'name' => $item->purchaseUnit->name]
                        : null,
                    'base_unit_id' => $item->base_unit_id,
                    'base_unit' => $item->relationLoaded('baseUnit') && $item->baseUnit !== null
                        ? ['id' => (int) $item->baseUnit->id, 'code' => $item->baseUnit->code, 'name' => $item->baseUnit->name]
                        : null,
                    'conversion_factor_snapshot' => (string) $item->conversion_factor_snapshot,
                    'received_input_qty' => (string) $item->received_input_qty,
                    'received_base_qty' => (string) $item->received_base_qty,
                    'rejected_input_qty' => (string) $item->rejected_input_qty,
                    'reject_reason' => $item->reject_reason,
                    'reject_notes' => $item->reject_notes,
                    'stock_movement_id' => $item->stock_movement_id,
                    'raw_material' => $item->relationLoaded('rawMaterial') && $item->rawMaterial !== null
                        ? [
                            'id' => (int) $item->rawMaterial->id,
                            'sku' => $item->rawMaterial->sku,
                            'name' => $item->rawMaterial->name,
                            'base_unit_id' => $item->rawMaterial->base_unit_id,
                            'base_unit' => $item->rawMaterial->relationLoaded('baseUnit') && $item->rawMaterial->baseUnit !== null
                                ? ['id' => (int) $item->rawMaterial->baseUnit->id, 'code' => $item->rawMaterial->baseUnit->code, 'name' => $item->rawMaterial->baseUnit->name]
                                : null,
                            'is_active' => (bool) $item->rawMaterial->is_active,
                            'is_deleted' => $item->rawMaterial->trashed(),
                        ]
                        : null,
                ];

                if ($canViewValuation) {
                    $row['capitalized_line_cost'] = $item->capitalized_line_cost !== null ? (string) $item->capitalized_line_cost : null;
                    $row['unit_cost_base_snapshot'] = $item->unit_cost_base_snapshot !== null ? (string) $item->unit_cost_base_snapshot : null;
                }

                return $row;
            }
        )->all());

        return [
            'id' => (int) $this->id,
            'gr_number' => $this->gr_number,
            'outlet_id' => (int) $this->outlet_id,
            'purchase_order_id' => (int) $this->purchase_order_id,
            'purchase_order' => $this->whenLoaded('purchaseOrder', fn () => $this->purchaseOrder === null ? null : [
                'id' => (int) $this->purchaseOrder->id,
                'po_number' => $this->purchaseOrder->po_number,
                'status' => $this->purchaseOrder->status,
                'order_date' => $this->purchaseOrder->order_date->toDateString(),
            ]),
            'supplier_id' => (int) $this->supplier_id,
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier === null ? null : [
                'id' => (int) $this->supplier->id,
                'code' => $this->supplier->code,
                'name' => $this->supplier->name,
                'contact_person' => $this->supplier->contact_person,
                'phone' => $this->supplier->phone,
            ]),
            'status' => $this->status,
            'received_date' => $this->received_date->toDateString(),
            'delivery_note_number' => $this->delivery_note_number,
            'notes' => $this->notes,
            'cancel_reason' => $this->cancel_reason,
            'created_by' => $this->created_by,
            'created_by_user' => $this->whenLoaded('createdBy', fn () => $this->createdBy === null ? null : [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ]),
            'posted_by' => $this->posted_by,
            'posted_at' => $this->posted_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'version' => (int) $this->version,
            'items' => $items,
            'events' => $this->whenLoaded('events', fn () => $this->events->map(
                function (PurchasingEvent $event) use ($canViewValuation): array {
                    $payload = $event->payload ?? [];
                    if (! $canViewValuation) {
                        $payload = array_intersect_key($payload, array_flip(self::INVENTORY_EVENT_KEYS));
                    }

                    return [
                        'id' => (int) $event->id,
                        'entity_type' => $event->entity_type,
                        'entity_id' => (int) $event->entity_id,
                        'event_type' => $event->event_type,
                        'actor_id' => $event->actor_id,
                        'payload' => $payload,
                        'created_at' => $event->created_at->toIso8601String(),
                    ];
                }
            )->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
