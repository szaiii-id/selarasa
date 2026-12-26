<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchasingEvent;
use App\Support\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PurchaseOrder */
class PurchaseOrderResource extends JsonResource
{
    private const INVENTORY_EVENT_KEYS = ['version', 'item_count', 'reason'];

    public function toArray(Request $request): array
    {
        $role = $request->user()?->roleValue();
        $canViewValuation = in_array($role, [Role::Admin->value, Role::Manager->value], true);

        $items = $this->whenLoaded('items', fn () => $this->items->map(
            function (PurchaseOrderItem $item) use ($canViewValuation): array {
                $remainingInput = BcMath::round(
                    bcsub((string) $item->ordered_input_qty, (string) $item->received_input_qty, 8),
                    4
                );
                $remainingBase = BcMath::round(
                    bcsub((string) $item->ordered_base_qty, (string) $item->received_base_qty, 8),
                    4
                );

                $row = [
                    'id' => (int) $item->id,
                    'purchase_order_id' => (int) $item->purchase_order_id,
                    'raw_material_id' => (int) $item->raw_material_id,
                    'supplier_sku_snapshot' => $item->supplier_sku_snapshot,
                    'purchase_unit_id' => $item->purchase_unit_id,
                    'purchase_unit' => $item->relationLoaded('purchaseUnit') && $item->purchaseUnit !== null
                        ? ['id' => (int) $item->purchaseUnit->id, 'code' => $item->purchaseUnit->code, 'name' => $item->purchaseUnit->name]
                        : null,
                    'base_unit_id' => $item->base_unit_id,
                    'base_unit' => $item->relationLoaded('baseUnit') && $item->baseUnit !== null
                        ? ['id' => (int) $item->baseUnit->id, 'code' => $item->baseUnit->code, 'name' => $item->baseUnit->name]
                        : null,
                    'conversion_factor_snapshot' => (string) $item->conversion_factor_snapshot,
                    'ordered_input_qty' => (string) $item->ordered_input_qty,
                    'ordered_base_qty' => (string) $item->ordered_base_qty,
                    'received_input_qty' => (string) $item->received_input_qty,
                    'received_base_qty' => (string) $item->received_base_qty,
                    'rejected_input_qty' => (string) $item->rejected_input_qty,
                    'invoiced_input_qty' => (string) $item->invoiced_input_qty,
                    'remaining_input_qty' => $remainingInput,
                    'remaining_base_qty' => $remainingBase,
                    'available_to_invoice_qty' => BcMath::round(
                        bcsub((string) $item->received_input_qty, (string) $item->invoiced_input_qty, 8),
                        4
                    ),
                    'notes' => $item->notes,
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
                    $row['unit_price_gross'] = (string) $item->unit_price_gross;
                    $row['line_discount_total'] = (string) $item->line_discount_total;
                    $row['line_net_before_tax'] = (string) $item->line_net_before_tax;
                    $row['line_tax_amount'] = (string) $item->line_tax_amount;
                    $row['line_total_gross'] = (string) $item->line_total_gross;
                    $row['line_capitalizable_cost_total'] = (string) $item->line_capitalizable_cost_total;
                    $row['posted_inventory_cost_total'] = (string) $item->posted_inventory_cost_total;
                }

                return $row;
            }
        )->all());

        $payload = [
            'id' => (int) $this->id,
            'po_number' => $this->po_number,
            'outlet_id' => (int) $this->outlet_id,
            'supplier_id' => (int) $this->supplier_id,
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier === null ? null : [
                'id' => (int) $this->supplier->id,
                'code' => $this->supplier->code,
                'name' => $this->supplier->name,
                'contact_person' => $this->supplier->contact_person,
                'phone' => $this->supplier->phone,
                'email' => $this->supplier->email,
                ...($canViewValuation ? ['payment_terms_days' => (int) $this->supplier->payment_terms_days] : []),
                'is_active' => (bool) $this->supplier->is_active,
            ]),
            'status' => $this->status,
            'order_date' => $this->order_date->toDateString(),
            'expected_delivery_date' => $this->expected_delivery_date?->toDateString(),
            ...($canViewValuation ? [
                'payment_terms_days_snapshot' => (int) $this->payment_terms_days_snapshot,
                'tax_treatment' => $this->tax_treatment,
                'tax_percent_snapshot' => (string) $this->tax_percent_snapshot,
                'is_tax_inclusive' => (bool) $this->is_tax_inclusive,
            ] : []),
            'notes' => $this->notes,
            'cancel_reason' => $this->cancel_reason,
            'close_reason' => $this->close_reason,
            'created_by' => $this->created_by,
            'created_by_user' => $this->whenLoaded('createdBy', fn () => $this->createdBy === null ? null : [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ]),
            'issued_by' => $this->issued_by,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'closed_by' => $this->closed_by,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'version' => (int) $this->version,
            'items' => $items,
            'events' => $this->whenLoaded('events', fn () => $this->events->map(
                function (PurchasingEvent $event) use ($canViewValuation): array {
                    $eventPayload = $event->payload ?? [];
                    if (! $canViewValuation) {
                        $eventPayload = array_intersect_key($eventPayload, array_flip(self::INVENTORY_EVENT_KEYS));
                    }

                    return [
                        'id' => (int) $event->id,
                        'entity_type' => $event->entity_type,
                        'entity_id' => (int) $event->entity_id,
                        'event_type' => $event->event_type,
                        'actor_id' => $event->actor_id,
                        'payload' => $eventPayload,
                        'created_at' => $event->created_at->toIso8601String(),
                    ];
                }
            )->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];

        if ($canViewValuation) {
            $payload['subtotal_gross'] = (string) $this->subtotal_gross;
            $payload['discount_total'] = (string) $this->discount_total;
            $payload['dpp_total'] = (string) $this->dpp_total;
            $payload['tax_total'] = (string) $this->tax_total;
            $payload['grand_total'] = (string) $this->grand_total;
        }

        return $payload;
    }
}
