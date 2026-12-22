<?php

declare(strict_types=1);

namespace App\Services\SalesChannel;

use App\DTOs\SalesChannel\ChannelTaxLine;
use App\DTOs\SalesChannel\ChannelTaxResult;
use App\Models\OutletSalesChannel;
use App\Support\BcMath;
use InvalidArgumentException;

/**
 * Previews the tax and service charge of a basket for one outlet channel.
 *
 * The service charge is a net charge added on top of the item prices, even
 * when those prices are tax inclusive. The formulas are:
 * - serviceCharge = service-chargeable lines * service charge rate
 * - itemTax = exclusive: taxable lines * tax rate
 *             inclusive: taxable lines * tax rate / (100 + tax rate),
 *             i.e. the tax component already contained in the price
 * - serviceChargeTax = charged (rounded) serviceCharge * tax rate when the
 *   outlet marks the service charge as taxable (always exclusive, never
 *   extracted)
 * - total = exclusive: subtotal + serviceCharge + tax
 *           inclusive: subtotal + serviceCharge + serviceChargeTax
 *
 * All intermediate math runs on bcmath at BcMath::SCALE. The service charge is
 * rounded to BcMath::MONEY_SCALE before it is taxed, so its tax always matches
 * the amount actually charged; every other money value is rounded once when it
 * leaves the service (half away from zero).
 */
final class ChannelTaxService
{
    /**
     * @param  list<ChannelTaxLine>  $lines
     */
    public function calculate(array $lines, OutletSalesChannel $config): ChannelTaxResult
    {
        $taxRate = $this->rate($config->tax_rate_percent, 'tax_rate_percent');
        $serviceChargeRate = $this->rate($config->service_charge_rate_percent, 'service_charge_rate_percent');
        $taxInclusive = (bool) $config->tax_inclusive;
        $serviceChargeTaxable = (bool) $config->service_charge_taxable;

        [$subtotal, $taxableItems, $serviceChargeableItems] = $this->summariseLines($lines);

        $serviceCharge = BcMath::round(
            $this->percentOf($serviceChargeableItems, $serviceChargeRate),
            BcMath::MONEY_SCALE,
        );

        $itemTax = BcMath::round(
            $taxInclusive
                ? $this->extractInclusiveTax($taxableItems, $taxRate)
                : $this->percentOf($taxableItems, $taxRate),
            BcMath::MONEY_SCALE,
        );

        $serviceChargeTax = $serviceChargeTaxable
            ? BcMath::round($this->percentOf($serviceCharge, $taxRate), BcMath::MONEY_SCALE)
            : '0.00';

        return ChannelTaxResult::fromComponents(
            subtotal: $subtotal,
            serviceCharge: $serviceCharge,
            itemTax: $itemTax,
            serviceChargeTax: $serviceChargeTax,
            taxableItemAmount: $taxableItems,
            taxRatePercent: $taxRate,
            serviceChargeRatePercent: $serviceChargeRate,
            taxInclusive: $taxInclusive,
        );
    }

    /**
     * Validate the lines and sum them per base. Line amounts are money, so
     * each one is validated before it can reach bcmath.
     *
     * @param  list<ChannelTaxLine>  $lines
     * @return array{0: string, 1: string, 2: string} [subtotal, taxable items, service-chargeable items]
     */
    private function summariseLines(array $lines): array
    {
        $subtotal = '0';
        $taxableItems = '0';
        $serviceChargeableItems = '0';

        foreach ($lines as $line) {
            $amount = $this->money($line->amount);

            $subtotal = bcadd($subtotal, $amount, BcMath::SCALE);

            if ($line->isTaxable) {
                $taxableItems = bcadd($taxableItems, $amount, BcMath::SCALE);
            }

            if ($line->isServiceChargeable) {
                $serviceChargeableItems = bcadd($serviceChargeableItems, $amount, BcMath::SCALE);
            }
        }

        return [
            BcMath::round($subtotal, BcMath::MONEY_SCALE),
            BcMath::round($taxableItems, BcMath::MONEY_SCALE),
            BcMath::round($serviceChargeableItems, BcMath::MONEY_SCALE),
        ];
    }

    private function percentOf(string $amount, string $percent): string
    {
        return bcdiv(bcmul($amount, $percent, BcMath::SCALE), '100', BcMath::SCALE);
    }

    /**
     * Tax contained in a gross tax-inclusive amount.
     */
    private function extractInclusiveTax(string $gross, string $percent): string
    {
        return bcdiv(
            bcmul($gross, $percent, BcMath::SCALE),
            bcadd('100', $percent, BcMath::SCALE),
            BcMath::SCALE,
        );
    }

    /**
     * Accept only plain non-negative decimals with at most two decimals.
     */
    private function money(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1) {
            throw new InvalidArgumentException(
                "Invalid money amount [{$value}]: expected a non-negative decimal with at most two decimals."
            );
        }

        return BcMath::round($value, BcMath::MONEY_SCALE);
    }

    /**
     * Rates come from a DB-constrained column, but an unsaved model can carry
     * anything: validate before it reaches bcmath.
     */
    private function rate(?string $value, string $field): string
    {
        $value = trim((string) $value);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $value) !== 1
            || bccomp($value, '100', BcMath::SCALE) > 0) {
            throw new InvalidArgumentException(
                "Invalid {$field} [{$value}]: expected a percentage between 0 and 100 with at most two decimals."
            );
        }

        return BcMath::round($value, BcMath::MONEY_SCALE);
    }
}
