<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\Models\ProductVariant;
use App\Models\VariantRecipeRevision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Persistence of a variant's recipe lines and its append-only revision log.
 *
 * Locking helpers always order by variant id so concurrent saves on two
 * variants (copy) acquire row locks in the same order and cannot deadlock.
 */
class VariantRecipeRepository implements VariantRecipeRepositoryInterface
{
    public function findVariant(int $variantId): ?ProductVariant
    {
        // A variant of a soft-deleted product has no live product row, and the
        // recipe code reads product.stock_mode / id / name: treat it as gone.
        return ProductVariant::query()
            ->with('product')
            ->whereHas('product')
            ->find($variantId);
    }

    public function lockVariant(int $variantId): ?ProductVariant
    {
        return ProductVariant::query()
            ->with('product')
            ->whereHas('product')
            ->lockForUpdate()
            ->find($variantId);
    }

    public function lockVariants(array $variantIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $variantIds)));
        sort($ids);

        return ProductVariant::query()
            ->with('product')
            ->whereHas('product')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function lines(ProductVariant $variant): Collection
    {
        return $variant->recipes()
            ->with(['unit', 'rawMaterial.baseUnit'])
            ->orderBy('sort_order')
            ->orderBy('raw_material_id')
            ->get();
    }

    public function replaceLines(ProductVariant $variant, array $rows): void
    {
        $this->deleteLines($variant);

        if ($rows !== []) {
            $variant->recipes()->createMany($rows);
        }
    }

    public function deleteLines(ProductVariant $variant): void
    {
        $variant->recipes()->delete();
    }

    public function createRevision(array $attributes): VariantRecipeRevision
    {
        return VariantRecipeRevision::query()->create($attributes);
    }

    public function paginateRevisions(int $variantId, int $perPage): LengthAwarePaginator
    {
        return VariantRecipeRevision::query()
            ->where('product_variant_id', $variantId)
            ->with('changedBy')
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function findRevision(int $variantId, int $revisionId): ?VariantRecipeRevision
    {
        return VariantRecipeRevision::query()
            ->where('product_variant_id', $variantId)
            ->with('changedBy')
            ->find($revisionId);
    }

    public function previousRevision(int $variantId, int $version): ?VariantRecipeRevision
    {
        return VariantRecipeRevision::query()
            ->where('product_variant_id', $variantId)
            ->where('version', '<', $version)
            ->orderByDesc('version')
            ->first();
    }

    public function paginateOverview(array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->overviewQuery($filters)->paginate($perPage);
    }

    public function allForOverview(array $filters): Collection
    {
        return $this->overviewQuery($filters)->get();
    }

    /**
     * Variant rows with every relation the resolver reads, eager loaded in
     * batch: recipe lines, their material with base unit and the active
     * outlet's balance, and the active outlet's price row.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ProductVariant>
     */
    private function overviewQuery(array $filters): Builder
    {
        $query = ProductVariant::query()
            ->with([
                'product.category',
                'recipes.unit',
                'recipes.rawMaterial.baseUnit',
                'recipes.rawMaterial.currentOutletIngredient',
                'outletSettings',
            ])
            // Soft-deleted products never surface in the overview.
            ->whereHas('product');

        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];

            $query->where(function (Builder $q) use ($search): void {
                $q->where('product_variants.name', 'ilike', "%{$search}%")
                    ->orWhere('product_variants.sku', 'ilike', "%{$search}%")
                    ->orWhereHas('product', function (Builder $product) use ($search): void {
                        $product->where('name', 'ilike', "%{$search}%")
                            ->orWhere('sku', 'ilike', "%{$search}%");
                    });
            });
        }

        if (isset($filters['category_id']) && $filters['category_id'] !== '') {
            $query->whereHas(
                'product',
                fn (Builder $product) => $product->where('category_id', (int) $filters['category_id'])
            );
        }

        if (! empty($filters['stock_mode'])) {
            $query->whereHas(
                'product',
                fn (Builder $product) => $product->where('stock_mode', (string) $filters['stock_mode'])
            );
        }

        // Boolean filters accept "true"/"false"/"1"/"0" from query strings.
        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('product_variants.is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['has_recipe']) && $filters['has_recipe'] !== '') {
            filter_var($filters['has_recipe'], FILTER_VALIDATE_BOOLEAN)
                ? $query->has('recipes')
                : $query->doesntHave('recipes');
        }

        return $query
            ->orderBy('product_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('id');
    }
}
