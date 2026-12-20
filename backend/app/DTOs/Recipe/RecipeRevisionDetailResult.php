<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

use App\Models\VariantRecipeRevision;

/**
 * One revision with its snapshot and the composition diff against the
 * revision right before it. The diff only carries composition (material,
 * unit, quantity), never rupiah, so inventory may read it too.
 */
final readonly class RecipeRevisionDetailResult
{
    /**
     * @param  list<array<string, mixed>>  $added
     * @param  list<array<string, mixed>>  $removed
     * @param  list<array<string, mixed>>  $changed
     */
    public function __construct(
        public VariantRecipeRevision $revision,
        public ?VariantRecipeRevision $previous,
        public array $added,
        public array $removed,
        public array $changed,
    ) {}
}
