<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\StockMovementRepositoryInterface;
use App\Models\StockMovement;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * Class StockMovementRepository
 *
 * Repository implementation for managing stock movement audit trails.
 */
class StockMovementRepository implements StockMovementRepositoryInterface
{
    /**
     * StockMovementRepository constructor.
     */
    public function __construct(
        protected StockMovement $model
    ) {}

    /**
     * Get all stock movements with optional filtering.
     *
     * @param  array  $filters  Filters (raw_material_id, movement_type, user_id (UUID), date range).
     * @param  int|null  $perPage  Number of items per page for pagination.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        // Load relations to avoid N+1 issues. The nested material balance is
        // needed for its stock fields (the legacy columns are deprecated).
        $query = $this->model->with(['rawMaterial.currentOutletIngredient', 'user', 'reversal:id,reference_movement_id,movement_type'])
            ->where('outlet_id', $this->resolveOutletId($filters));

        if (! empty($filters['raw_material_id'])) {
            $query->where('raw_material_id', $filters['raw_material_id']);
        }

        if (! empty($filters['movement_type'])) {
            $query->ofType($filters['movement_type']);
        }

        // Filter by user_id (UUID format string)
        if (! empty($filters['user_id'])) {
            $query->where('user_id', $filters['user_id']);
        }

        // ==========================================
        // DATE RANGE FILTER
        // ==========================================
        // Use range comparisons instead of whereDate() so the created_at index
        // can be used. The upper bound is exclusive at the start of the next day,
        // which still includes the entire end_date (00:00:00 → 23:59:59),
        // preventing missed records like a movement at 09:21 on the same day.
        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }
        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<', Carbon::parse($filters['end_date'])->addDay()->startOfDay());
        }

        $query->recent();

        if ($perPage) {
            return $query->paginate($perPage);
        }

        return $query->get();
    }

    /**
     * Get stock movements for a specific raw material.
     */
    public function getByRawMaterialId(int $rawMaterialId, ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->with('user')
            ->where('outlet_id', app(OutletContext::class)->id())
            ->where('raw_material_id', $rawMaterialId)
            ->recent();

        if ($perPage) {
            return $query->paginate($perPage);
        }

        return $query->get();
    }

    /**
     * Find a stock movement by its ID.
     */
    public function findById(int $id): ?StockMovement
    {
        return $this->model->with(['rawMaterial.currentOutletIngredient', 'user', 'reversal:id,reference_movement_id,movement_type'])->find($id);
    }

    /**
     * Find a movement by ID with a row lock (reversal serialization).
     */
    public function lockById(int $id): ?StockMovement
    {
        return $this->model->newQuery()->lockForUpdate()->find($id);
    }

    /**
     * Cost trail of one material, newest first, with optional date filters.
     */
    public function getCostHistory(int $rawMaterialId, array $filters = [], ?int $perPage = null): LengthAwarePaginator
    {
        $query = $this->model->newQuery()
            ->with(['user', 'inputUnit', 'reversal:id,reference_movement_id,movement_type'])
            ->where('outlet_id', $this->resolveOutletId($filters))
            ->where('raw_material_id', $rawMaterialId);

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }

        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<', Carbon::parse($filters['end_date'])->addDay()->startOfDay());
        }

        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage ?? 15);
    }

    /**
     * Record a new stock movement (In, Out, Adjustment).
     *
     * @param  array  $data  Data for creating a stock movement log.
     */
    public function create(array $data): StockMovement
    {
        return $this->model->create($data);
    }

    public function findByIdempotencyKey(string $key): ?StockMovement
    {
        return $this->model->newQuery()
            ->with(['rawMaterial.category', 'rawMaterial.currentOutletIngredient', 'user'])
            ->where('idempotency_key', $key)
            ->first();
    }

    public function lastPurchaseUnitCost(int $rawMaterialId, int $outletId): ?string
    {
        $cost = $this->model->newQuery()
            ->where('raw_material_id', $rawMaterialId)
            ->where('outlet_id', $outletId)
            ->where('movement_type', 'PURCHASE_IN')
            ->where('qty_delta', '>', 0)
            ->whereNotNull('unit_cost_snapshot')
            ->orderByDesc('id')
            ->value('unit_cost_snapshot');

        return $cost !== null ? (string) $cost : null;
    }

    /**
     * Every movement query must be scoped to one outlet. Callers pass the
     * resolved OutletContext id; fall back to it so a forgotten filter can
     * never turn the audit trail into a cross-outlet query.
     *
     * @param  array<string, mixed>  $filters
     */
    private function resolveOutletId(array $filters): int
    {
        return (int) ($filters['outlet_id'] ?? app(OutletContext::class)->id());
    }
}
