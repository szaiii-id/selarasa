<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\ProductVariant;
use App\Models\VariantRecipe;
use App\Models\VariantRecipeRevision;
use Illuminate\Database\Eloquent\Collection;

interface VariantRecipeRepositoryInterface
{
    /**
     * Find a variant (not soft-deleted) with its product loaded.
     */
    public function findVariant(int $variantId): ?ProductVariant;

    /**
     * Lock one variant row for the duration of the current transaction.
     */
    public function lockVariant(int $variantId): ?ProductVariant;

    /**
     * Lock several variant rows in ascending id order (deadlock-safe).
     *
     * @param  list<int>  $variantIds
     * @return Collection<int, ProductVariant>
     */
    public function lockVariants(array $variantIds): Collection;

    /**
     * Current recipe lines ordered for display.
     *
     * @return Collection<int, VariantRecipe>
     */
    public function lines(ProductVariant $variant): Collection;

    /**
     * Replace every line of the variant (atomic replace-all).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceLines(ProductVariant $variant, array $rows): void;

    /**
     * Remove every line of the variant.
     */
    public function deleteLines(ProductVariant $variant): void;

    /**
     * Append one immutable revision row.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function createRevision(array $attributes): VariantRecipeRevision;
}
