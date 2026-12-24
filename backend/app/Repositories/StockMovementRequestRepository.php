<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\StockMovementRequestRepositoryInterface;
use App\Models\StockMovementRequest;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

class StockMovementRequestRepository implements StockMovementRequestRepositoryInterface
{
    public function __construct(
        protected StockMovementRequest $model
    ) {}

    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->newQuery()
            ->with(['rawMaterial.category', 'rawMaterial.currentOutletIngredient', 'requestedBy', 'reviewedBy', 'resultingMovement'])
            ->where('outlet_id', (int) ($filters['outlet_id'] ?? app(OutletContext::class)->id()));

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['raw_material_id'])) {
            $query->where('raw_material_id', $filters['raw_material_id']);
        }

        if (! empty($filters['requested_by'])) {
            $query->where('requested_by', $filters['requested_by']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }

        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<', Carbon::parse($filters['end_date'])->addDay()->startOfDay());
        }

        $query->orderByDesc('created_at')->orderByDesc('id');

        if ($perPage) {
            return $query->paginate($perPage);
        }

        return $query->get();
    }

    public function findById(int $id): ?StockMovementRequest
    {
        return $this->model->newQuery()
            ->with(['rawMaterial.category', 'rawMaterial.currentOutletIngredient', 'requestedBy', 'reviewedBy', 'resultingMovement'])
            ->find($id);
    }

    public function lockById(int $id): ?StockMovementRequest
    {
        return $this->model->newQuery()
            ->lockForUpdate()
            ->find($id);
    }

    public function findByIdempotencyKey(string $key): ?StockMovementRequest
    {
        return $this->model->newQuery()
            ->with(['rawMaterial.category', 'rawMaterial.currentOutletIngredient', 'requestedBy', 'reviewedBy'])
            ->where('idempotency_key', $key)
            ->first();
    }

    public function create(array $data): StockMovementRequest
    {
        return $this->model->newQuery()->create($data);
    }

    public function update(StockMovementRequest $request, array $attributes): bool
    {
        return $request->update($attributes);
    }
}
