<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * Everything the Back Office recipe screen needs for one variant: identity,
 * the displayed lines and the active outlet's cost summary.
 */
final readonly class RecipeDetailResult
{
    /**
     * @param  list<RecipeItemResult>  $items
     */
    public function __construct(
        public int $productId,
        public string $productName,
        public int $variantId,
        public string $variantSku,
        public string $variantName,
        public string $stockMode,
        public int $recipeVersion,
        public string $outletCode,
        public array $items,
        public RecipeCostResult $summary,
    ) {}
}
