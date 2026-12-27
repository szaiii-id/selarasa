<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CashierShift;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderPayment;
use App\Models\RawMaterial;
use App\Models\StockMovement;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full Back Office order detail: snapshots, financials and the order's stock
 * movements. `gross_margin` is subtotal - HPP and only defined when the HPP
 * snapshot is complete.
 *
 * @mixin Order
 */
class OrderBackOfficeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $totalHpp = $this->total_hpp_snapshot;

        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'version' => $this->version,
            'paid_amount' => $this->paid_amount,
            'remaining_amount' => $this->remaining_amount,
            'open_bill_id' => $this->open_bill_id,
            'is_grace_period_order' => (bool) $this->is_grace_period_order,
            'has_stock_warning' => (bool) $this->has_stock_warning,
            'outlet' => $this->whenLoaded('outlet', fn (): ?array => $this->outlet === null ? null : [
                'id' => $this->outlet->id,
                'code' => $this->outlet->code,
                'name' => $this->outlet->name,
                'timezone' => $this->outlet->timezone,
            ]),
            'cashier' => $this->whenLoaded('cashier', fn (): ?array => $this->cashier === null ? null : [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
                'username' => $this->cashier->username,
            ]),
            'cashier_shift_id' => $this->cashier_shift_id,
            'is_remote_order' => (bool) $this->is_remote_order,
            'suppress_kds' => (bool) $this->suppress_kds,
            'kds_released_at' => $this->kds_released_at?->toIso8601String(),
            'inventory_deduction_status' => $this->inventory_deduction_status,
            'sync_review_status' => $this->sync_review_status,
            // The void dialog warns when a cash order still sits on an open
            // shift: the cashier must hand the physical money back.
            'shift_is_open' => $this->cashierShift?->status === CashierShift::STATUS_OPEN,
            'channel' => [
                'id' => $this->sales_channel_id,
                'code' => $this->channel_code_snapshot,
                'name' => $this->channel_name_snapshot,
                'type' => $this->channel_type_snapshot,
            ],
            'channel_config_snapshot' => [
                'commission_percent' => $this->commission_percent_snapshot,
                'tax_rate_percent' => $this->tax_rate_percent_snapshot,
                'service_charge_rate_percent' => $this->service_charge_rate_percent_snapshot,
                'tax_inclusive' => (bool) $this->tax_inclusive_snapshot,
                'service_charge_taxable' => (bool) $this->service_charge_taxable_snapshot,
            ],
            'amounts' => [
                'subtotal_amount' => $this->subtotal_amount,
                'service_charge_amount' => $this->service_charge_amount,
                'item_tax_amount' => $this->item_tax_amount,
                'service_charge_tax_amount' => $this->service_charge_tax_amount,
                'tax_amount' => $this->tax_amount,
                'rounding_amount' => $this->rounding_amount,
                'grand_total' => $this->grand_total,
            ],
            'financials' => [
                'commission_amount' => $this->commission_amount,
                'net_proceeds' => $this->net_proceeds,
                'merchant_payout_estimate' => $this->merchant_payout_estimate,
                'total_hpp' => $totalHpp,
                'gross_margin' => $totalHpp !== null
                    ? BcMath::round(bcsub((string) $this->subtotal_amount, (string) $totalHpp, BcMath::MONEY_SCALE), BcMath::MONEY_SCALE)
                    : null,
            ],
            'hpp_status' => $this->hpp_status,
            'rounding_amount' => $this->rounding_amount,
            'total_paid' => bcadd((string) $this->grand_total, (string) $this->rounding_amount, 2),
            'payment_method' => $this->whenLoaded('payments', function (): ?string {
                $methods = $this->payments
                    ->where('status', '!=', OrderPayment::STATUS_VOIDED)
                    ->pluck('payment_method')
                    ->unique();

                return $methods->count() > 1 ? 'split' : $methods->first();
            }),
            'cash_paid_total' => $this->whenLoaded('payments', fn (): string => $this->sumPayments(['cash'])),
            'non_cash_direct_paid_total' => $this->whenLoaded(
                'payments',
                fn (): string => $this->sumPayments(['qris', 'edc_debit', 'edc_credit', 'bank_transfer', 'va', 'ewallet', 'card_3ds']),
            ),
            'remote_paid_total' => $this->whenLoaded(
                'payments',
                fn (): string => $this->sumPayments(['va', 'ewallet', 'card_3ds']),
            ),
            'aggregator_paid_total' => $this->whenLoaded('payments', fn (): string => $this->sumPayments(['external_aggregator'])),
            'items' => $this->whenLoaded('items', fn (): array => $this->items
                ->map(fn (OrderItem $item): array => [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name' => $item->product_name_snapshot,
                    'variant_name' => $item->variant_name_snapshot,
                    'sku' => $item->sku_snapshot,
                    'is_taxable' => (bool) $item->is_taxable_snapshot,
                    'is_service_chargeable' => (bool) $item->is_service_chargeable_snapshot,
                    'unit_base_price' => $item->unit_base_price,
                    'unit_modifiers_total' => $item->unit_modifiers_total,
                    'unit_price' => $item->unit_price,
                    'quantity' => $item->quantity,
                    'line_subtotal' => $item->line_subtotal,
                    'unit_hpp' => $item->unit_hpp_snapshot,
                    'line_hpp' => $item->line_hpp_snapshot,
                    'hpp_status' => $item->hpp_status,
                    'notes' => $item->notes,
                    'modifiers' => $item->modifiers
                        ->map(fn (OrderItemModifier $modifier): array => [
                            'modifier_group_id' => $modifier->modifier_group_id,
                            'modifier_option_id' => $modifier->modifier_option_id,
                            'group_name' => $modifier->group_name_snapshot,
                            'option_name' => $modifier->option_name_snapshot,
                            'price_delta' => $modifier->price_delta_snapshot,
                        ])
                        ->all(),
                ])
                ->all()),
            'payments' => $this->whenLoaded('payments', fn (): array => $this->payments
                ->map(fn (OrderPayment $payment): array => [
                    'id' => $payment->id,
                    'payment_method' => $payment->payment_method,
                    'provider' => $payment->provider,
                    'status' => $payment->status,
                    'amount' => $payment->amount,
                    'applied_amount' => $payment->applied_amount,
                    'tendered_amount' => $payment->tendered_amount,
                    'cash_received' => $payment->cash_received,
                    'change_amount' => $payment->change_amount,
                    'external_reference' => $payment->external_reference,
                    'reference_number' => $payment->reference_number,
                    'issuer_label' => $payment->issuer_label,
                    'card_last4' => $payment->card_last4,
                    'payment_intent_id' => $payment->payment_intent_id,
                    'voided_at' => $payment->voided_at?->toIso8601String(),
                    'void_reason' => $payment->void_reason,
                    'void_reference' => $payment->void_reference,
                    'paid_at' => $payment->paid_at->toIso8601String(),
                ])
                ->all()),
            'stock_movements' => $this->whenLoaded('stockMovements', function (): array {
                /** @var Order $order */
                $order = $this->resource;
                /** @var Collection<int, StockMovement> $movements */
                $movements = $order->getRelation('stockMovements');

                return $movements
                    ->map(fn (StockMovement $movement): array => [
                        'id' => $movement->id,
                        'movement_type' => $movement->movement_type,
                        'raw_material' => [
                            'id' => $movement->raw_material_id,
                            'name' => $movement->rawMaterial instanceof RawMaterial ? $movement->rawMaterial->name : null,
                            'sku' => $movement->rawMaterial instanceof RawMaterial ? $movement->rawMaterial->sku : null,
                        ],
                        'qty_delta' => $movement->qty_delta,
                        'unit_cost' => $movement->unit_cost_snapshot,
                        'reference_movement_id' => $movement->reference_movement_id,
                        'created_at' => $movement->created_at->toIso8601String(),
                    ])
                    ->all();
            }),
            'customer_note' => $this->customer_note,
            'void' => [
                'voided_at' => $this->voided_at?->toIso8601String(),
                'voided_by' => $this->voided_by,
                'void_reason' => $this->void_reason,
            ],
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $methods
     */
    private function sumPayments(array $methods): string
    {
        $total = '0';

        foreach ($this->payments as $payment) {
            if ($payment->status === OrderPayment::STATUS_VOIDED) {
                continue;
            }

            if (in_array($payment->payment_method, $methods, true)) {
                $total = bcadd($total, (string) $payment->amount, 8);
            }
        }

        return BcMath::round($total, 2);
    }
}
