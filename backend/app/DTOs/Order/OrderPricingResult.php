<?php

declare(strict_types=1);

namespace App\DTOs\Order;

/**
 * Server-computed bill of one order (PRD-SR-ORD-001).
 *
 * Money is bcmath at 2 decimals. `totalHpp` is null unless the HPP status is
 * complete (mirroring RecipeCostResult); every amount is a snapshot candidate.
 */
final readonly class OrderPricingResult
{
    public const HPP_COMPLETE = 'complete';

    public const HPP_INCOMPLETE = 'incomplete';

    public const HPP_MISSING_RECIPE = 'missing_recipe';

    public const HPP_NOT_APPLICABLE = 'not_applicable';

    /**
     * @param  list<PricedLine>  $lines
     */
    public function __construct(
        public array $lines,
        public string $subtotalAmount,
        public string $serviceChargeAmount,
        public string $itemTaxAmount,
        public string $serviceChargeTaxAmount,
        public string $taxAmount,
        public string $roundingAmount,
        public string $grandTotal,
        public string $commissionAmount,
        public string $netProceeds,
        public string $merchantPayoutEstimate,
        public ?string $totalHpp,
        public string $hppStatus,
    ) {}
}
