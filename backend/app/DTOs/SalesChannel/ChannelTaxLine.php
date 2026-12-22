<?php

declare(strict_types=1);

namespace App\DTOs\SalesChannel;

/**
 * One basket line fed to the tax preview.
 *
 * `amount` is the gross selling price of the line (channel price times
 * quantity) as a plain decimal string with at most two decimals. The flags
 * mirror the product flags: only taxable lines enter the tax base and only
 * service-chargeable lines enter the service charge base.
 */
final readonly class ChannelTaxLine
{
    public function __construct(
        public string $amount,
        public bool $isTaxable = true,
        public bool $isServiceChargeable = true,
    ) {}
}
