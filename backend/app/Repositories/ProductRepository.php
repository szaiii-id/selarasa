<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Models\Product;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Class ProductRepository
 *
 * Repository implementation for managing menu products.
 */
class ProductRepository implements ProductRepositoryInterface
{
    public function __construct(
        protected Product $model,
        protected OutletContext $outletContext
    ) {}

    /**
     * Get all products with optional filtering.
     *
     * @param  array<string, mixed>  $filters  Filters (search, category_id, stock_mode, is_active, is_available).
     * @param  int|null  $perPage  Number of items per page for pagination.
     * @return Collection<int, Product>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        // Variant outlet rows are always eager loaded for the current outlet
        // only; the relation itself carries the outlet constraint.
        $query = $this->model->newQuery()->with(['category', 'variants.outletSettings']);

        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('sku', 'ilike', "%{$search}%")
                    ->orWhereHas('variants', function (Builder $variants) use ($search): void {
                        $variants->where('sku', 'ilike', "%{$search}%");
                    });
            });
        }

        if (isset($filters['category_id']) && $filters['category_id'] !== '') {
            $query->where('category_id', (int) $filters['category_id']);
        }

        if (! empty($filters['stock_mode'])) {
            $query->where('stock_mode', (string) $filters['stock_mode']);
        }

        // Boolean filter accepts "true"/"false"/"1"/"0" from query strings.
        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['is_available']) && $filters['is_available'] !== '') {
            $this->applyAvailabilityFilter(
                $query,
                filter_var($filters['is_available'], FILTER_VALIDATE_BOOLEAN)
            );
        }

        $query->ordered();

        return $perPage ? $query->paginate($perPage) : $query->get();
    }

    public function findById(int $id): ?Product
    {
        return $this->model->newQuery()
            ->with(['variants.outletSettings'])
            ->find($id);
    }

    public function create(array $data): Product
    {
        return $this->model->newQuery()->create($data);
    }

    public function update(int $id, array $data): bool
    {
        $product = $this->findById($id);

        return $product?->update($data) ?? false;
    }

    public function delete(int $id): bool
    {
        $product = $this->findById($id);

        return $product?->delete() ?? false;
    }

    /**
     * Filter by effective availability at the current outlet:
     * product active AND a variant active AND that variant available there.
     * `false` means "not effectively available", including unassigned rows.
     */
    private function applyAvailabilityFilter(Builder $query, bool $available): void
    {
        if ($available) {
            $query->where('is_active', true)
                ->whereHas('variants', function (Builder $variants): void {
                    $variants->where('is_active', true)
                        ->whereHas('outletSettings', function (Builder $settings): void {
                            $settings->where('is_available', true);
                        });
                });

            return;
        }

        $query->where(function (Builder $q): void {
            $q->where('is_active', false)
                ->orWhereDoesntHave('variants', function (Builder $variants): void {
                    $variants->where('is_active', true)
                        ->whereHas('outletSettings', function (Builder $settings): void {
                            $settings->where('is_available', true);
                        });
                });
        });
    }
}
