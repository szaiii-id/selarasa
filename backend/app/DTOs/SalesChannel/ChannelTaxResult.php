<?php

declare(strict_types=1);

namespace App\DTOs\SalesChannel;

use App\Support\BcMath;

/**
 * Tax and service charge preview of a basket for one outlet sales channel.
 *
 * Every money field is a bcmath string with exactly two decimals. The
 * invariants are guaranteed by fromComponents():
 * - `tax` is always `itemTax` plus `serviceChargeTax`.
 * - Exclusive mode (`taxInclusive` false): `total` is `subtotal` plus
 *   `serviceCharge` plus `tax`; the tax is added on top of the prices.
 * - Inclusive mode (`taxInclusive` true): `total` is `subtotal` plus
 *   `serviceCharge` plus `serviceChargeTax`; `itemTax` is a component already
 *   contained in `subtotal`.
 * - `taxableItemAmount` is the gross sum of the taxable lines, so in inclusive
 *   mode `taxableItemAmount - itemTax` is the net item amount.
 */
final readonly class ChannelTaxResult
{
    private function __construct(
        public string $subtotal,
        public string $serviceCharge,
        public string $itemTax,
        public string $serviceChargeTax,
        public string $tax,
        public string $total,
        public string $taxableItemAmount,
        public string $taxRatePercent,
        public string $serviceChargeRatePercent,
        public bool $taxInclusive,
    ) {}

    /**
     * Build the preview from its independently computed components, deriving
     * `tax` and `total` so they can never drift from the invariant.
     */
    public static function fromComponents(
        string $subtotal,
        string $serviceCharge,
        string $itemTax,
        string $serviceChargeTax,
        string $taxableItemAmount,
        string $taxRatePercent,
        string $serviceChargeRatePercent,
        bool $taxInclusive,
    ): self {
        $tax = bcadd($itemTax, $serviceChargeTax, BcMath::MONEY_SCALE);

        $total = $taxInclusive
            ? bcadd(bcadd($subtotal, $serviceCharge, BcMath::MONEY_SCALE), $serviceChargeTax, BcMath::MONEY_SCALE)
            : bcadd(bcadd($subtotal, $serviceCharge, BcMath::MONEY_SCALE), $tax, BcMath::MONEY_SCALE);

        return new self(
            subtotal: $subtotal,
            serviceCharge: $serviceCharge,
            itemTax: $itemTax,
            serviceChargeTax: $serviceChargeTax,
            tax: $tax,
            total: $total,
            taxableItemAmount: $taxableItemAmount,
            taxRatePercent: $taxRatePercent,
            serviceChargeRatePercent: $serviceChargeRatePercent,
            taxInclusive: $taxInclusive,
        );
    }
}
