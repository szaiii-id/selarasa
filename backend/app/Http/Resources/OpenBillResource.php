<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\Order\OrderPricingResult;
use App\Models\OpenBill;
use App\Models\OpenBillEvent;
use App\Models\OpenBillItem;
use App\Models\OpenBillItemModifier;
use App\Services\Dining\OpenBillService;
use App\Support\BcMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Cashier-safe Open Bill payload: no HPP, commission, payout or WAC.
 *
 * @mixin OpenBill
 */
class OpenBillResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isEqualSplitShare = $this->equal_split_parent_bill_id !== null;
        $runningSubtotal = $isEqualSplitShare
            ? (string) ($this->equal_split_allocated_subtotal ?? '0')
            : $this->items
                ->where('status', OpenBillItem::STATUS_FIRED)
                ->reduce(
                    static fn (string $carry, OpenBillItem $item): string => bcadd($carry, (string) $item->line_subtotal_snapshot, BcMath::SCALE),
                    '0',
                );

        $pricing = $this->resource instanceof OpenBill ? $this->resource->getAttribute('pricing') : null;

        $splitContext = $this->resource instanceof OpenBill
            ? $this->resource->getSplitContext()
            : null;

        if (! is_array($splitContext) && $this->resource instanceof OpenBill) {
            app(OpenBillService::class)->hydrateSplitContext([$this->resource]);
            $splitContext = $this->resource->getSplitContext();
        }

        $splitContext = is_array($splitContext) ? $splitContext : [
            'is_split_group' => false,
            'active_siblings_count' => 0,
            'sibling_bills' => [],
            'group_version' => 0,
        ];

        return [
            'id' => $this->id,
            'bill_number' => $this->bill_number,
            'status' => $this->status,
            'version' => $this->version,
            'current_round_no' => $this->current_round_no,
            'guest_label' => $this->guest_label,
            'split_group_id' => (int) $this->split_group_id,
            'split_group_version' => (int) $splitContext['group_version'],
            'equal_split_parent_bill_id' => $this->equal_split_parent_bill_id !== null ? (int) $this->equal_split_parent_bill_id : null,
            'equal_split_index' => $this->equal_split_index !== null ? (int) $this->equal_split_index : null,
            'equal_split_count' => $this->equal_split_count !== null ? (int) $this->equal_split_count : null,
            'equal_split_allocated_subtotal' => $this->equal_split_allocated_subtotal,
            'equal_split_allocated_service_charge' => $this->equal_split_allocated_service_charge,
            'equal_split_allocated_item_tax' => $this->equal_split_allocated_item_tax,
            'equal_split_allocated_service_charge_tax' => $this->equal_split_allocated_service_charge_tax,
            'equal_split_allocated_tax' => $this->equal_split_allocated_tax,
            'equal_split_allocated_rounding' => $this->equal_split_allocated_rounding,
            'equal_split_allocated_grand_total' => $this->equal_split_allocated_grand_total,
            'is_equal_split_share' => $isEqualSplitShare,
            'is_equal_split_parent' => $this->status === OpenBill::STATUS_SPLIT && ! $isEqualSplitShare,
            'is_split_group' => (bool) $splitContext['is_split_group'],
            'active_siblings_count' => (int) $splitContext['active_siblings_count'],
            'sibling_bills' => $splitContext['sibling_bills'],
            'payment_intent' => $this->resource instanceof OpenBill
                ? $this->resource->getPaymentIntentContext()
                : null,
            'dining_table' => $this->whenLoaded('diningTable', fn (): ?array => $this->diningTable === null ? null : [
                'id' => $this->diningTable->id,
                'code' => $this->diningTable->code,
                'name' => $this->diningTable->name,
            ]),
            'channel' => [
                'id' => $this->sales_channel_id,
                'code' => $this->channel_code_snapshot,
                'name' => $this->channel_name_snapshot,
                'type' => $this->channel_type_snapshot,
            ],
            'channel_rates' => [
                'tax_percent' => $this->tax_percent_snapshot,
                'service_charge_percent' => $this->service_charge_percent_snapshot,
                'commission_percent' => $this->commission_percent_snapshot,
                'tax_inclusive' => (bool) $this->tax_inclusive_snapshot,
                'service_charge_taxable' => (bool) $this->service_charge_taxable_snapshot,
            ],
            'running_subtotal' => BcMath::round($runningSubtotal, BcMath::MONEY_SCALE),
            'pricing' => $this->when($pricing instanceof OrderPricingResult, fn (): array => [
                'subtotal_amount' => $pricing->subtotalAmount,
                'service_charge_amount' => $pricing->serviceChargeAmount,
                'item_tax_amount' => $pricing->itemTaxAmount,
                'service_charge_tax_amount' => $pricing->serviceChargeTaxAmount,
                'tax_amount' => $pricing->taxAmount,
                'rounding_amount' => $pricing->roundingAmount,
                'grand_total' => $pricing->grandTotal,
            ]),
            'proforma' => [
                'printed_at' => $this->bill_printed_at?->toIso8601String(),
                'print_count' => (int) $this->proforma_print_count,
                'needs_reprint' => (bool) $this->proforma_needs_reprint,
            ],
            'items' => $this->whenLoaded('items', fn (): array => $this->items
                ->map(fn (OpenBillItem $item): array => [
                    'id' => $item->id,
                    'origin_bill_id' => $item->origin_bill_id,
                    'split_from_item_id' => $item->split_from_item_id !== null ? (int) $item->split_from_item_id : null,
                    'origin_bill_number' => $item->origin_bill_id !== $item->open_bill_id
                        ? $item->originBill?->bill_number
                        : null,
                    'product_name' => $item->product_name_snapshot,
                    'variant_name' => $item->variant_name_snapshot,
                    'sku' => $item->sku_snapshot,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price_snapshot,
                    'modifiers_unit_total' => $item->modifiers_unit_total_snapshot,
                    'line_subtotal' => $item->line_subtotal_snapshot,
                    'notes' => $item->notes,
                    'status' => $item->status,
                    'round_no' => $item->round_no,
                    'fired_at' => $item->fired_at?->toIso8601String(),
                    'voided_at' => $item->voided_at?->toIso8601String(),
                    'void_reason' => $item->void_reason,
                    'modifiers' => $item->modifiers
                        ->map(fn (OpenBillItemModifier $modifier): array => [
                            'modifier_group_id' => $modifier->modifier_group_id,
                            'modifier_option_id' => $modifier->modifier_option_id,
                            'group_name' => $modifier->group_name_snapshot,
                            'option_name' => $modifier->option_name_snapshot,
                            'price_delta' => $modifier->price_delta_snapshot,
                        ])
                        ->all(),
                ])
                ->all()),
            'events' => $this->whenLoaded('events', fn (): array => $this->events
                ->map(fn (OpenBillEvent $event): array => [
                    'id' => $event->id,
                    'event_type' => $event->event_type,
                    'actor' => $event->actor?->name,
                    'approved_by' => $event->approvedBy?->name,
                    'reason' => $event->reason,
                    'metadata' => $event->metadata,
                    'occurred_at' => $event->occurred_at->toIso8601String(),
                ])
                ->all()),
            'opened_at' => $this->opened_at->toIso8601String(),
            'settled_at' => $this->settled_at === null ? null : $this->settled_at->toIso8601String(),
            'cancelled_at' => $this->cancelled_at === null ? null : $this->cancelled_at->toIso8601String(),
        ];
    }
}
