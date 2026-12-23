<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\DTOs\Order\OrderPricingResult;
use App\DTOs\Order\PricedLine;
use App\DTOs\SalesChannel\ChannelTaxLine;
use App\Models\OutletSalesChannel;
use App\Services\SalesChannel\ChannelTaxService;
use App\Support\BcMath;

/**
 * Prices one order server-side: line subtotals, tax and service charge through
 * ChannelTaxService (single source of truth), commission and proceeds.
 *
 * The client's amounts are never used here; they are only compared against
 * these results to detect a stale checkout (409 catalog_changed).
 */
final class OrderPricingService
{
    public function __construct(
        private readonly ChannelTaxService $taxService,
    ) {}

    /**
     * @param  list<array{
     *     unit_price: string,
     *     quantity: int,
     *     is_taxable: bool,
     *     is_service_chargeable: bool,
     *     unit_hpp: ?string,
     *     hpp_status: string
     * }>  $lines
     */
    public function price(array $lines, OutletSalesChannel $channel): OrderPricingResult
    {
        $taxLines = [];
        $pricedLines = [];
        $hppSum = '0';
        $statuses = [];

        foreach ($lines as $line) {
            $unitPrice = BcMath::round($line['unit_price'], BcMath::MONEY_SCALE);
            $lineSubtotal = BcMath::round(
                bcmul($unitPrice, (string) $line['quantity'], BcMath::SCALE),
                BcMath::MONEY_SCALE,
            );

            $lineHpp = $line['unit_hpp'] !== null
                ? BcMath::round(bcmul($line['unit_hpp'], (string) $line['quantity'], BcMath::SCALE), BcMath::MONEY_SCALE)
                : null;

            if ($lineHpp !== null) {
                $hppSum = bcadd($hppSum, $lineHpp, BcMath::SCALE);
            }

            $statuses[] = $line['hpp_status'];
            $taxLines[] = new ChannelTaxLine(
                $lineSubtotal,
                $line['is_taxable'],
                $line['is_service_chargeable'],
            );
            $pricedLines[] = new PricedLine($unitPrice, $lineSubtotal, $lineHpp, $line['hpp_status']);
        }

        $tax = $this->taxService->calculate($taxLines, $channel);

        $hppStatus = $this->aggregateHppStatus($statuses);
        $totalHpp = $hppStatus === OrderPricingResult::HPP_COMPLETE || $hppStatus === OrderPricingResult::HPP_NOT_APPLICABLE
            ? BcMath::round($hppSum, BcMath::MONEY_SCALE)
            : null;

        $commission = BcMath::round(
            $this->percentOf($tax->subtotal, $channel->commission_percent),
            BcMath::MONEY_SCALE,
        );

        $rounding = '0.00';
        $grandTotal = bcadd($tax->total, $rounding, BcMath::MONEY_SCALE);

        return new OrderPricingResult(
            lines: $pricedLines,
            subtotalAmount: $tax->subtotal,
            serviceChargeAmount: $tax->serviceCharge,
            itemTaxAmount: $tax->itemTax,
            serviceChargeTaxAmount: $tax->serviceChargeTax,
            taxAmount: $tax->tax,
            roundingAmount: $rounding,
            grandTotal: $grandTotal,
            commissionAmount: $commission,
            netProceeds: bcsub($tax->subtotal, $commission, BcMath::MONEY_SCALE),
            merchantPayoutEstimate: bcsub($grandTotal, $commission, BcMath::MONEY_SCALE),
            totalHpp: $totalHpp,
            hppStatus: $hppStatus,
        );
    }

    /**
     * @param  list<string>  $statuses
     */
    private function aggregateHppStatus(array $statuses): string
    {
        $statuses = array_values(array_unique($statuses));

        return match (true) {
            in_array(OrderPricingResult::HPP_MISSING_RECIPE, $statuses, true) => OrderPricingResult::HPP_MISSING_RECIPE,
            in_array(OrderPricingResult::HPP_INCOMPLETE, $statuses, true) => OrderPricingResult::HPP_INCOMPLETE,
            $statuses === [OrderPricingResult::HPP_NOT_APPLICABLE] => OrderPricingResult::HPP_NOT_APPLICABLE,
            default => OrderPricingResult::HPP_COMPLETE,
        };
    }

    private function percentOf(string $amount, string $percent): string
    {
        return bcdiv(bcmul($amount, $percent, BcMath::SCALE), '100', BcMath::SCALE);
    }
}
