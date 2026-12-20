<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\ProductVariant;
use App\Models\VariantRecipe;
use App\Models\VariantRecipeRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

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

    /**
     * One page of a variant's revision history, newest version first.
     *
     * @return LengthAwarePaginator<int, VariantRecipeRevision>
     */
    public function paginateRevisions(int $variantId, int $perPage): LengthAwarePaginator;

    /**
     * A revision of exactly this variant, or null when it belongs to another
     * one (cross-variant ids must read as 404, never as someone else's data).
     */
    public function findRevision(int $variantId, int $revisionId): ?VariantRecipeRevision;

    /**
     * The revision right before a version, used to compute the diff.
     */
    public function previousRevision(int $variantId, int $version): ?VariantRecipeRevision;

    /**
     * One page of variants for the recipe overview, with every relation the
     * resolver and the cost summary need eager loaded.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, ProductVariant>
     */
    public function paginateOverview(array $filters, int $perPage): LengthAwarePaginator;

    /**
     * The same filtered set without pagination, used when a financial status
     * filter has to be evaluated in PHP.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, ProductVariant>
     */
    public function allForOverview(array $filters): Collection;
}
