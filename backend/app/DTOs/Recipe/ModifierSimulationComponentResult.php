<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * One line of the final composition after modifier rules were applied, with
 * the material identity needed by the Back Office simulator.
 *
 * Quantities are bcmath strings at 4 decimals, money at 2. Cost fields are
 * null when the active outlet has no usable WAC for the material.
 */
final readonly class ModifierSimulationComponentResult
{
    public function __construct(
        public int $rawMaterialId,
        public string $rawMaterialName,
        public string $rawMaterialSku,
        public int $baseUnitId,
        public string $baseUnitCode,
        public string $netQtyBase,
        public string $grossQtyBase,
        public string $yieldPercent,
        public ?string $wacUnitCost,
        public ?string $lineHpp,
        public bool $costAvailable,
    ) {}
}
