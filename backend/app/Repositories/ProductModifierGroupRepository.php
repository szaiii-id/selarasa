<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ProductModifierGroupRepositoryInterface;
use App\Models\Product;
use App\Models\ProductModifierGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Persistence of the product <-> modifier group attachments.
 *
 * The pivot is global (not outlet scoped) and has no soft deletes: a detach
 * removes the row. Product lookups keep the SoftDeletes scope, so a deleted
 * product is never a valid attach target.
 */
class ProductModifierGroupRepository implements ProductModifierGroupRepositoryInterface
{
    public function __construct(
        protected ProductModifierGroup $model
    ) {}

    public function findProduct(int $productId): ?Product
    {
        return Product::query()->find($productId);
    }

    public function lockProduct(int $productId): ?Product
    {
        return Product::query()->lockForUpdate()->find($productId);
    }

    public function attachmentsForProduct(int $productId): Collection
    {
        return $this->model->newQuery()
            ->where('product_id', $productId)
            ->with([
                'modifierGroup' => function (BelongsTo $query): void {
                    $query->withCount('options');
                },
            ])
            ->ordered()
            ->get();
    }

    public function replaceForProduct(int $productId, array $rows): void
    {
        $this->model->newQuery()->where('product_id', $productId)->delete();

        if ($rows !== []) {
            foreach ($rows as $row) {
                $this->model->newQuery()->create($row);
            }
        }
    }

    public function countForProduct(int $productId): int
    {
        return $this->model->newQuery()->where('product_id', $productId)->count();
    }
}
