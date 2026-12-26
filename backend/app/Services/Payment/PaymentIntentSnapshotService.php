<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Order\OrderPricingResult;
use App\Models\OpenBill;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemModifier;
use App\Support\RequestFingerprint;
use Illuminate\Database\Eloquent\Collection;

/**
 * Deterministic snapshots stored in payment_intents for "pay first, settle
 * later" (PRD-SR-PAY-003 §4.2, §7.3).
 */
final class PaymentIntentSnapshotService
{
    /**
     * @param  Collection<int, OpenBillItem>  $items
     */
    public function openBillFingerprint(OpenBill $bill, Collection $items): string
    {
        $itemIds = $items->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $modifiers = $itemIds === []
            ? collect()
            : OpenBillItemModifier::query()
                ->whereIn('open_bill_item_id', $itemIds)
                ->orderBy('id')
                ->get()
                ->groupBy('open_bill_item_id');

        $payload = [
            'source_type' => 'open_bill',
            'outlet_id' => (int) $bill->outlet_id,
            'open_bill_id' => (int) $bill->id,
            'version' => (int) $bill->version,
            'status' => (string) $bill->status,
            'dining_table_id' => $bill->dining_table_id !== null ? (int) $bill->dining_table_id : null,
            'split_group_id' => (int) $bill->split_group_id,
            'sales_channel_id' => (int) $bill->sales_channel_id,
            'channel_code_snapshot' => (string) $bill->channel_code_snapshot,
            'channel_name_snapshot' => (string) $bill->channel_name_snapshot,
            'channel_type_snapshot' => (string) $bill->channel_type_snapshot,
            'tax_percent_snapshot' => (string) $bill->tax_percent_snapshot,
            'service_charge_percent_snapshot' => (string) $bill->service_charge_percent_snapshot,
            'commission_percent_snapshot' => (string) $bill->commission_percent_snapshot,
            'tax_inclusive_snapshot' => (bool) $bill->tax_inclusive_snapshot,
            'service_charge_taxable_snapshot' => (bool) $bill->service_charge_taxable_snapshot,
            'items' => $items->map(function (OpenBillItem $item) use ($modifiers): array {
                $itemModifiers = $modifiers->get((int) $item->id, collect());

                return [
                    'id' => (int) $item->id,
                    'product_variant_id' => (int) $item->product_variant_id,
                    'quantity' => (int) $item->quantity,
                    'unit_price_snapshot' => (string) $item->unit_price_snapshot,
                    'modifiers_unit_total_snapshot' => (string) $item->modifiers_unit_total_snapshot,
                    'line_subtotal_snapshot' => (string) $item->line_subtotal_snapshot,
                    'notes' => $item->notes,
                    'modifiers' => $itemModifiers->map(static fn (OpenBillItemModifier $modifier): array => [
                        'modifier_group_id' => (int) $modifier->modifier_group_id,
                        'modifier_option_id' => (int) $modifier->modifier_option_id,
                        'group_name_snapshot' => (string) $modifier->group_name_snapshot,
                        'option_name_snapshot' => (string) $modifier->option_name_snapshot,
                        'price_delta_snapshot' => (string) $modifier->price_delta_snapshot,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];

        if ($bill->equal_split_parent_bill_id !== null) {
            $payload['equal_split'] = [
                'parent_bill_id' => (int) $bill->equal_split_parent_bill_id,
                'index' => (int) $bill->equal_split_index,
                'count' => (int) $bill->equal_split_count,
                'grand_total' => (string) $bill->equal_split_allocated_grand_total,
                'subtotal' => (string) $bill->equal_split_allocated_subtotal,
            ];
        }

        return RequestFingerprint::make($payload);
    }

    /**
     * @param  array<string, mixed>  $channel
     * @param  array<string, mixed>  $channelConfig
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function pricingSnapshot(
        array $channel,
        array $channelConfig,
        string $channelConfigHash,
        OrderPricingResult $pricing,
        array $lines,
    ): array {
        return [
            'snapshot_version' => 1,
            'sales_channel_id' => (int) $channel['id'],
            'channel_config_hash' => $channelConfigHash,
            'channel' => [
                'id' => (int) $channel['id'],
                'code' => (string) $channel['code'],
                'name' => (string) $channel['name'],
                'channel_type' => (string) $channel['channel_type'],
            ],
            'channel_config' => $channelConfig,
            'pricing' => [
                'subtotal_amount' => $pricing->subtotalAmount,
                'service_charge_amount' => $pricing->serviceChargeAmount,
                'item_tax_amount' => $pricing->itemTaxAmount,
                'service_charge_tax_amount' => $pricing->serviceChargeTaxAmount,
                'tax_amount' => $pricing->taxAmount,
                'rounding_amount' => $pricing->roundingAmount,
                'grand_total' => $pricing->grandTotal,
                'commission_amount' => $pricing->commissionAmount,
                'net_proceeds' => $pricing->netProceeds,
                'merchant_payout_estimate' => $pricing->merchantPayoutEstimate,
            ],
            'lines' => $lines,
        ];
    }
}
