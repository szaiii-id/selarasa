<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\UnitRepositoryInterface;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class UnitRepository implements UnitRepositoryInterface
{
    public function __construct(
        protected Unit $model
    ) {}

    /**
     * @return Collection<int, Unit>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->newQuery();

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('code', 'ilike', "%{$search}%")
                    ->orWhere('name', 'ilike', "%{$search}%");
            });
        }

        if (! empty($filters['dimension'])) {
            $query->where('dimension', $filters['dimension']);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $query->orderBy('dimension')->orderBy('code');

        return $perPage ? $query->paginate($perPage) : $query->get();
    }

    public function findById(int $id): ?Unit
    {
        return $this->model->newQuery()->find($id);
    }

    public function findByCode(string $code): ?Unit
    {
        return $this->model->newQuery()->where('code', strtoupper($code))->first();
    }

    public function create(array $data): Unit
    {
        return $this->model->newQuery()->create($data);
    }

    public function update(int $id, array $data): bool
    {
        $unit = $this->findById($id);

        return $unit?->update($data) ?? false;
    }

    public function delete(int $id): bool
    {
        $unit = $this->findById($id);

        return $unit?->delete() ?? false;
    }

    public function isInUse(Unit $unit): bool
    {
        $usedByMaterial = RawMaterial::withTrashed()
            ->where('base_unit_id', $unit->id)
            ->orWhere('default_purchase_unit_id', $unit->id)
            ->orWhere('default_recipe_unit_id', $unit->id)
            ->orWhereRaw('lower(unit) = ?', [mb_strtolower($unit->code)])
            ->exists();

        if ($usedByMaterial) {
            return true;
        }

        return UnitConversion::query()
            ->where('from_unit_id', $unit->id)
            ->orWhere('to_unit_id', $unit->id)
            ->exists();
    }

    /**
     * @param  list<int>  $unitIds
     * @return Collection<int, Unit>
     */
    public function lockShared(array $unitIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $unitIds)));
        sort($ids);

        if ($ids === []) {
            return new Collection;
        }

        return $this->model->newQuery()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->sharedLock()
            ->get();
    }
}
