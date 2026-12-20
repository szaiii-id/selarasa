<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ProductRepositoryInterface;
use App\Models\Product;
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
        protected Product $model
    ) {}

    /**
     * Get all products with optional filtering.
     *
     * @param  array<string, mixed>  $filters  Filters (search, category_id, stock_mode, is_active).
     * @param  int|null  $perPage  Number of items per page for pagination.
     * @return Collection<int, Product>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->newQuery()->with('category');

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

        $query->ordered();

        return $perPage ? $query->paginate($perPage) : $query->get();
    }

    public function findById(int $id): ?Product
    {
        return $this->model->newQuery()->find($id);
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
}
