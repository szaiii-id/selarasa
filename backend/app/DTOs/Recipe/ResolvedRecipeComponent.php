<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * One resolved BOM line: base-unit quantities plus the active outlet's cost
 * snapshot for the raw material.
 *
 * Quantities are bcmath strings rounded to 4 decimals, money to 2. When the
 * outlet has no usable cost for the material, `wacUnitCost` and `lineHpp` are
 * null and `costAvailable` is false.
 */
final readonly class ResolvedRecipeComponent
{
    public function __construct(
        public int $rawMaterialId,
        public int $baseUnitId,
        public string $netQtyBase,
        public string $grossQtyBase,
        public string $yieldPercentSnapshot,
        public ?string $wacUnitCost,
        public ?string $lineHpp,
        public bool $costAvailable,
    ) {}
}
