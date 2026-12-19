<?php

declare(strict_types=1);

namespace App\DTOs;

/**
 * Result of a Moving WAC calculation. All values are bcmath decimal strings;
 * quantities and values are rounded to 4 decimals.
 */
final readonly class WacResult
{
    public function __construct(
        public string $stockQty,
        public string $inventoryValue,
        public string $wacUnitCost,
    ) {}

    /**
     * @return array{stock_qty: string, inventory_value: string, wac_unit_cost: string}
     */
    public function toArray(): array
    {
        return [
            'stock_qty' => $this->stockQty,
            'inventory_value' => $this->inventoryValue,
            'wac_unit_cost' => $this->wacUnitCost,
        ];
    }
}
