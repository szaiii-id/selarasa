<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\RawMaterialRepositoryInterface;
use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Class RawMaterialRepository
 *
 * Repository implementation for managing raw materials data.
 */
class RawMaterialRepository implements RawMaterialRepositoryInterface
{
    /**
     * RawMaterialRepository constructor.
     */
    public function __construct(
        protected RawMaterial $model
    ) {}

    /**
     * Get all raw materials with optional filtering and relations.
     *
     * @param  array  $filters  Filters (search, category_id, is_active, is_low_stock).
     * @param  int|null  $perPage  Number of items per page for pagination.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        // Always load category relation to prevent N+1 query problem. The
        // balance is eager-loaded for the outlet this request operates on, so
        // stock fields never fall back to the legacy material columns.
        $query = $this->model->with(['category', 'currentOutletIngredient']);

        // Search filter — matches name or SKU
        if (! empty($filters['search'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('name', 'ilike', "%{$filters['search']}%")
                    ->orWhere('sku', 'ilike', "%{$filters['search']}%");
            });
        }

        // Category filter
        if (! empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        // Active filter — handles boolean as string ("true" / "false") or boolean
        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        // Low stock filter — stock <= minimum stock at the current outlet
        if (! empty($filters['is_low_stock'])) {
            $query->whereHas(
                'currentOutletIngredient',
                fn (Builder $balance) => $balance->whereColumn('stock_qty', '<=', 'minimum_stock')
            );
        }

        // Out of stock (stok = 0) at the current outlet
        if (! empty($filters['is_out_of_stock'])) {
            $query->whereHas(
                'currentOutletIngredient',
                fn (Builder $balance) => $balance->where('stock_qty', '=', 0)
            );
        }

        $query->latest();

        if ($perPage) {
            return $query->paginate($perPage);
        }

        return $query->get();
    }

    /**
     * Find a raw material by its ID.
     */
    public function findById(int $id): ?RawMaterial
    {
        return $this->model->with(['category', 'currentOutletIngredient'])->find($id);
    }

    /**
     * Find a raw material by its SKU.
     */
    public function findBySku(string $sku): ?RawMaterial
    {
        return $this->model->with(['category', 'currentOutletIngredient'])->where('sku', $sku)->first();
    }

    /**
     * Create a new raw material.
     */
    public function create(array $data): RawMaterial
    {
        return $this->model->create($data);
    }

    /**
     * Update an existing raw material.
     */
    public function update(int $id, array $data): bool
    {
        $material = $this->findById($id);

        if (! $material) {
            return false;
        }

        return $material->update($data);
    }

    /**
     * Delete a raw material (Soft Delete).
     */
    public function delete(int $id): bool
    {
        $material = $this->findById($id);

        if (! $material) {
            return false;
        }

        return $material->delete();
    }

    /**
     * Get raw materials that are at or below their minimum stock level.
     */
    public function getLowStockMaterials(): Collection
    {
        return $this->model->with(['category', 'currentOutletIngredient'])
            ->active()
            ->lowStock()
            ->latest()
            ->get();
    }

    /**
     * @param  list<int>  $materialIds
     * @return Collection<int, RawMaterial>
     */
    public function lockShared(array $materialIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $materialIds)));
        sort($ids);

        if ($ids === []) {
            return new Collection;
        }

        return $this->model->withTrashed()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->sharedLock()
            ->get();
    }
}
