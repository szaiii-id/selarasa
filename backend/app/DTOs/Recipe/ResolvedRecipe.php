<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * Read-only outcome of resolving a variant's recipe against the active outlet.
 *
 * Components are ordered by raw_material_id so downstream callers can lock
 * the corresponding rows (FOR UPDATE) in a deterministic, deadlock-free order.
 */
final readonly class ResolvedRecipe
{
    /**
     * @param  list<ResolvedRecipeComponent>  $components
     */
    public function __construct(
        public int $productVariantId,
        public string $stockMode,
        public int $recipeVersion,
        public array $components,
    ) {}
}
