<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

use App\Models\ProductVariant;

/**
 * One variant row of the recipe overview: the variant (with its page
 * relations loaded), its resolved recipe detail and whether it has lines.
 */
final readonly class RecipeOverviewRow
{
    public function __construct(
        public ProductVariant $variant,
        public RecipeDetailResult $detail,
        public bool $hasRecipe,
    ) {}
}
