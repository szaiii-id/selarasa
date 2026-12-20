<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ProductCategoryRepositoryInterface;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Class ProductCategoryRepository
 *
 * Repository implementation for managing menu product categories.
 */
class ProductCategoryRepository implements ProductCategoryRepositoryInterface
{
    public function __construct(
        protected ProductCategory $model
    ) {}

    /**
     * Get all product categories with optional filtering.
     *
     * @param  array<string, mixed>  $filters  Filters (search, parent_id, is_active).
     * @param  int|null  $perPage  Number of items per page for pagination.
     * @return Collection<int, ProductCategory>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->newQuery();

        if (! empty($filters['search'])) {
            $search = (string) $filters['search'];
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('slug', 'ilike', "%{$search}%");
            });
        }

        if (isset($filters['parent_id']) && $filters['parent_id'] !== '') {
            $query->where('parent_id', (int) $filters['parent_id']);
        }

        // Boolean filter accepts "true"/"false"/"1"/"0" from query strings.
        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $query->ordered();

        return $perPage ? $query->paginate($perPage) : $query->get();
    }

    public function findById(int $id): ?ProductCategory
    {
        return $this->model->newQuery()->find($id);
    }

    public function create(array $data): ProductCategory
    {
        return $this->model->newQuery()->create($data);
    }

    public function update(int $id, array $data): bool
    {
        $category = $this->findById($id);

        return $category?->update($data) ?? false;
    }

    public function delete(int $id): bool
    {
        $category = $this->findById($id);

        return $category?->delete() ?? false;
    }

    public function hasChildren(int $id): bool
    {
        return $this->model->newQuery()->where('parent_id', $id)->exists();
    }
}
