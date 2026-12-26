<?php

declare(strict_types=1);

namespace App\Services\Dining;

use App\DTOs\Order\CheckoutOrderItemData;
use App\DTOs\Order\OrderPricingResult;
use App\DTOs\Order\PricedLine;
use App\Models\OpenBill;
use App\Support\BcMath;

/**
 * Integer-rupiah allocation for Equal Split nominal shares (PRD-SR-OBL-002).
 *
 * The grand total is distributed first: base = intdiv(total, parts), with the
 * remainder cents assigned to the last `rem` shares (each differs by at most
 * Rp1). Components are allocated with the same rule and the residual is
 * balanced in the share's rounding allocation so the sum of all shares equals
 * the source bill exactly.
 */
final class EqualSplitAllocationService
{
    /**
     * @return list<string> two-decimal money strings, one per share
     */
    public function allocate(string $total, int $parts): array
    {
        $cents = (int) BcMath::round(bcmul($total, '100', BcMath::SCALE), 0);
        $base = intdiv($cents, $parts);
        $remainder = $cents % $parts;
        $result = [];

        for ($index = 0; $index < $parts; $index++) {
            $shareCents = $base + ($index >= ($parts - $remainder) ? 1 : 0);
            $result[] = bcdiv((string) $shareCents, '100', BcMath::MONEY_SCALE);
        }

        return $result;
    }

    /**
     * @return list<array{index: int, subtotal: string, service_charge: string, item_tax: string, service_charge_tax: string, tax: string, rounding: string, grand_total: string}>
     */
    public function allocateComponents(OpenBill $source, OrderPricingResult $pricing, int $parts): array
    {
        $grand = $this->allocate($pricing->grandTotal, $parts);
        $subtotal = $this->allocate($pricing->subtotalAmount, $parts);
        $service = $this->allocate($pricing->serviceChargeAmount, $parts);
        $itemTax = $this->allocate($pricing->itemTaxAmount, $parts);
        $serviceTax = $this->allocate($pricing->serviceChargeTaxAmount, $parts);
        $taxInclusive = (bool) $source->tax_inclusive_snapshot;
        $rows = [];

        for ($index = 0; $index < $parts; $index++) {
            $tax = BcMath::round(bcadd($itemTax[$index], $serviceTax[$index], BcMath::SCALE), BcMath::MONEY_SCALE);
            $components = $taxInclusive
                ? bcadd(bcadd($subtotal[$index], $service[$index], BcMath::MONEY_SCALE), $serviceTax[$index], BcMath::MONEY_SCALE)
                : bcadd(bcadd($subtotal[$index], $service[$index], BcMath::MONEY_SCALE), $tax, BcMath::MONEY_SCALE);
            $rounding = BcMath::round(bcsub($grand[$index], $components, BcMath::SCALE), BcMath::MONEY_SCALE);

            $rows[] = [
                'index' => $index + 1,
                'subtotal' => $subtotal[$index],
                'service_charge' => $service[$index],
                'item_tax' => $itemTax[$index],
                'service_charge_tax' => $serviceTax[$index],
                'tax' => $tax,
                'rounding' => $rounding,
                'grand_total' => $grand[$index],
            ];
        }

        return $rows;
    }

    public function priceShare(OpenBill $share, OpenBill $parent): OrderPricingResult
    {
        $subtotal = BcMath::round((string) ($share->equal_split_allocated_subtotal ?? '0'), BcMath::MONEY_SCALE);
        $service = BcMath::round((string) ($share->equal_split_allocated_service_charge ?? '0'), BcMath::MONEY_SCALE);
        $itemTax = BcMath::round((string) ($share->equal_split_allocated_item_tax ?? '0'), BcMath::MONEY_SCALE);
        $serviceTax = BcMath::round((string) ($share->equal_split_allocated_service_charge_tax ?? '0'), BcMath::MONEY_SCALE);
        $tax = BcMath::round(bcadd($itemTax, $serviceTax, BcMath::SCALE), BcMath::MONEY_SCALE);
        $rounding = BcMath::round((string) ($share->equal_split_allocated_rounding ?? '0'), BcMath::MONEY_SCALE);
        $grand = BcMath::round((string) ($share->equal_split_allocated_grand_total ?? '0'), BcMath::MONEY_SCALE);
        $commissionRate = BcMath::round((string) $parent->commission_percent_snapshot, BcMath::MONEY_SCALE);
        $commission = BcMath::round(
            bcdiv(bcmul($subtotal, $commissionRate, BcMath::SCALE), '100', BcMath::SCALE),
            BcMath::MONEY_SCALE,
        );
        $net = BcMath::round(bcsub($subtotal, $commission, BcMath::SCALE), BcMath::MONEY_SCALE);
        $payout = BcMath::round(bcsub($grand, $commission, BcMath::SCALE), BcMath::MONEY_SCALE);
        $line = new PricedLine($subtotal, $subtotal, null, OrderPricingResult::HPP_NOT_APPLICABLE);

        return new OrderPricingResult(
            lines: [$line],
            subtotalAmount: $subtotal,
            serviceChargeAmount: $service,
            itemTaxAmount: $itemTax,
            serviceChargeTaxAmount: $serviceTax,
            taxAmount: $tax,
            roundingAmount: $rounding,
            grandTotal: $grand,
            commissionAmount: $commission,
            netProceeds: $net,
            merchantPayoutEstimate: $payout,
            totalHpp: null,
            hppStatus: OrderPricingResult::HPP_NOT_APPLICABLE,
        );
    }

    /**
     * Prepared-item entry for OrderCheckoutService::writeSettledOrder.
     *
     * @return list<array<string, mixed>>
     */
    public function syntheticPrepared(OpenBill $share, OpenBill $parent): array
    {
        $index = (int) ($share->equal_split_index ?? 1);
        $count = (int) ($share->equal_split_count ?? 1);
        $subtotal = BcMath::round((string) ($share->equal_split_allocated_subtotal ?? '0'), BcMath::MONEY_SCALE);

        return [[
            'item' => new CheckoutOrderItemData(
                variantId: 0,
                quantity: 1,
                selectedOptionIds: [],
                notes: null,
            ),
            'variant' => null,
            'product' => null,
            'is_equal_split_synthetic' => true,
            'product_name_snapshot' => "Equal Split {$index}/{$count} — {$parent->bill_number}",
            'variant_name_snapshot' => 'Equal Split',
            'sku_snapshot' => 'EQUAL-SPLIT',
            'is_taxable' => true,
            'is_service_chargeable' => true,
            'unit_base_price' => $subtotal,
            'unit_modifiers_total' => '0.00',
            'unit_price' => $subtotal,
            'resolved_recipe' => null,
            'hpp_status' => OrderPricingResult::HPP_NOT_APPLICABLE,
            'unit_hpp' => null,
            'selected_modifiers' => [],
        ]];
    }
}
