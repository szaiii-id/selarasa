<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * One recipe line as rendered by the Back Office recipe API.
 *
 * Quantities are bcmath strings at 4 decimals; cost fields are null when the
 * active outlet has no usable cost for the raw material. The inventory view
 * drops the cost fields (see RecipeItemInventoryResource).
 */
final readonly class RecipeItemResult
{
    public function __construct(
        public int $rawMaterialId,
        public string $rawMaterialName,
        public string $rawMaterialSku,
        public int $inputUnitId,
        public string $inputUnitCode,
        public string $netQty,
        public string $baseUnitCode,
        public string $netQtyBase,
        public string $yieldPercent,
        public string $grossQtyBase,
        public string $conversionPath,
        public bool $costAvailable,
        public ?string $wacUnitCost,
        public ?string $lineHpp,
    ) {}
}
