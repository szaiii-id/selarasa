<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\VariantRecipeRepositoryInterface;
use App\Models\ProductVariant;
use App\Models\VariantRecipeRevision;
use Illuminate\Database\Eloquent\Collection;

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
        return ProductVariant::query()->with('product')->find($variantId);
    }

    public function lockVariant(int $variantId): ?ProductVariant
    {
        return ProductVariant::query()
            ->with('product')
            ->lockForUpdate()
            ->find($variantId);
    }

    public function lockVariants(array $variantIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $variantIds)));
        sort($ids);

        return ProductVariant::query()
            ->with('product')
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
}
