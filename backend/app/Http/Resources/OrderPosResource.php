<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderPayment;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * POS order detail / receipt. Deliberately omits HPP, commission, net
 * proceeds and payout estimates for every role (PRD-SR-ORD-001 §8).
 *
 * @mixin Order
 */
class OrderPosResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'version' => $this->version,
            'paid_amount' => $this->paid_amount,
            'remaining_amount' => $this->remaining_amount,
            'open_bill_id' => $this->open_bill_id,
            'inventory_deduction_status' => $this->inventory_deduction_status,
            'channel' => [
                'id' => $this->sales_channel_id,
                'code' => $this->channel_code_snapshot,
                'name' => $this->channel_name_snapshot,
                'type' => $this->channel_type_snapshot,
            ],
            'subtotal_amount' => $this->subtotal_amount,
            'service_charge_amount' => $this->service_charge_amount,
            'item_tax_amount' => $this->item_tax_amount,
            'service_charge_tax_amount' => $this->service_charge_tax_amount,
            'tax_amount' => $this->tax_amount,
            'tax_inclusive' => (bool) $this->tax_inclusive_snapshot,
            'rounding_amount' => $this->rounding_amount,
            'grand_total' => $this->grand_total,
            'total_paid' => bcadd((string) $this->grand_total, (string) $this->rounding_amount, 2),
            'payments' => $this->whenLoaded('payments', fn (): array => $this->payments
                ->map(fn (OrderPayment $payment): array => [
                    'id' => $payment->id,
                    'payment_method' => $payment->payment_method,
                    'provider' => $payment->provider,
                    'payment_status' => $payment->payment_status,
                    'status' => $payment->status,
                    'amount' => $payment->amount,
                    'applied_amount' => $payment->applied_amount,
                    'tendered_amount' => $payment->tendered_amount,
                    'cash_received' => $payment->cash_received,
                    'change_amount' => $payment->change_amount,
                    'external_reference' => $payment->external_reference,
                    'reference_number' => $payment->reference_number,
                    'external_payment_id' => $payment->external_payment_id,
                    'issuer_label' => $payment->issuer_label,
                    'card_last4' => $payment->card_last4,
                    'payment_intent_id' => $payment->payment_intent_id,
                    'voided_at' => $payment->voided_at?->toIso8601String(),
                    'void_reason' => $payment->void_reason,
                    'void_reference' => $payment->void_reference,
                ])
                ->all()),
            'items' => $this->whenLoaded('items', fn (): array => $this->items
                ->map(fn (OrderItem $item): array => [
                    'id' => $item->id,
                    'product_name' => $item->product_name_snapshot,
                    'variant_name' => $item->variant_name_snapshot,
                    'sku' => $item->sku_snapshot,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_subtotal' => $item->line_subtotal,
                    'notes' => $item->notes,
                    'allow_restock_on_refund' => $item->product_id !== null
                        && (bool) (Product::withTrashed()->whereKey($item->product_id)->value('allow_restock_on_refund') ?? false),
                    'modifiers' => $item->modifiers
                        ->map(fn (OrderItemModifier $modifier): array => [
                            'group_name' => $modifier->group_name_snapshot,
                            'option_name' => $modifier->option_name_snapshot,
                            'price_delta' => $modifier->price_delta_snapshot,
                        ])
                        ->all(),
                ])
                ->all()),
            'active_payment_intent' => $this->whenLoaded(
                'activePaymentIntent',
                fn (): ?array => $this->activePaymentIntent === null
                    ? null
                    : (new PaymentIntentPosResource($this->activePaymentIntent))->toArray($request),
            ),
            'customer_note' => $this->customer_note,
            'completed_at' => $this->completed_at->toIso8601String(),
        ];
    }
}
