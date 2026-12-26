<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\PurchasingEvent;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierPayment;
use App\Support\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupplierInvoice */
class SupplierInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $remaining = BcMath::round(
            bcsub((string) $this->grand_total, (string) $this->paid_amount, BcMath::SCALE),
            2
        );

        return [
            'id' => (int) $this->id,
            'invoice_number' => $this->invoice_number,
            'normalized_invoice_number' => $this->normalized_invoice_number,
            'outlet_id' => (int) $this->outlet_id,
            'supplier_id' => (int) $this->supplier_id,
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier === null ? null : [
                'id' => (int) $this->supplier->id,
                'code' => $this->supplier->code,
                'name' => $this->supplier->name,
                'contact_person' => $this->supplier->contact_person,
                'phone' => $this->supplier->phone,
            ]),
            'purchase_order_id' => (int) $this->purchase_order_id,
            'purchase_order' => $this->whenLoaded('purchaseOrder', fn () => $this->purchaseOrder === null ? null : [
                'id' => (int) $this->purchaseOrder->id,
                'po_number' => $this->purchaseOrder->po_number,
                'status' => $this->purchaseOrder->status,
                'order_date' => $this->purchaseOrder->order_date->toDateString(),
            ]),
            'status' => $this->status,
            'invoice_date' => $this->invoice_date->toDateString(),
            'due_date' => $this->due_date->toDateString(),
            'payment_terms_days_snapshot' => (int) $this->payment_terms_days_snapshot,
            'tax_treatment' => $this->tax_treatment,
            'tax_percent_snapshot' => (string) $this->tax_percent_snapshot,
            'is_tax_inclusive' => (bool) $this->is_tax_inclusive,
            'subtotal_gross' => (string) $this->subtotal_gross,
            'discount_total' => (string) $this->discount_total,
            'dpp_total' => (string) $this->dpp_total,
            'tax_total' => (string) $this->tax_total,
            'grand_total' => (string) $this->grand_total,
            'price_variance_total' => (string) $this->price_variance_total,
            'variance_reason' => $this->variance_reason,
            'paid_amount' => (string) $this->paid_amount,
            'remaining_amount' => $remaining,
            'notes' => $this->notes,
            'void_reason' => $this->void_reason,
            'created_by' => $this->created_by,
            'created_by_user' => $this->whenLoaded('createdBy', fn () => $this->createdBy === null ? null : [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ]),
            'voided_by' => $this->voided_by,
            'voided_at' => $this->voided_at?->toIso8601String(),
            'version' => (int) $this->version,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(
                fn (SupplierInvoiceItem $item): array => (new SupplierInvoiceItemResource($item))->resolve($request)
            )->all()),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(
                fn (SupplierPayment $payment): array => (new SupplierPaymentResource($payment))->resolve($request)
            )->all()),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(
                fn (PurchasingEvent $event): array => [
                    'id' => (int) $event->id,
                    'entity_type' => $event->entity_type,
                    'entity_id' => (int) $event->entity_id,
                    'event_type' => $event->event_type,
                    'actor_id' => $event->actor_id,
                    'payload' => $event->payload ?? [],
                    'created_at' => $event->created_at->toIso8601String(),
                ]
            )->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
