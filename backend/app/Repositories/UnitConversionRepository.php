<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class UnitConversionRepository implements UnitConversionRepositoryInterface
{
    public function __construct(
        protected UnitConversion $model
    ) {}

    /**
     * @return Collection<int, UnitConversion>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->newQuery()->with(['fromUnit', 'toUnit', 'ingredient']);

        if (($filters['scope'] ?? null) === 'global') {
            $query->whereNull('ingredient_id');
        } elseif (($filters['scope'] ?? null) === 'ingredient') {
            $query->whereNotNull('ingredient_id');
        }

        if (! empty($filters['ingredient_id'])) {
            $query->where('ingredient_id', $filters['ingredient_id']);
        }

        if (! empty($filters['unit_id'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('from_unit_id', $filters['unit_id'])
                    ->orWhere('to_unit_id', $filters['unit_id']);
            });
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $query->orderBy('ingredient_id')->orderBy('from_unit_id')->orderBy('to_unit_id');

        return $perPage ? $query->paginate($perPage) : $query->get();
    }

    public function findById(int $id): ?UnitConversion
    {
        return $this->model->newQuery()
            ->with(['fromUnit', 'toUnit', 'ingredient'])
            ->find($id);
    }

    public function create(array $data): UnitConversion
    {
        return $this->model->newQuery()->create($data);
    }

    public function update(int $id, array $data): bool
    {
        $conversion = $this->model->newQuery()->find($id);

        return $conversion?->update($data) ?? false;
    }

    public function delete(int $id): bool
    {
        $conversion = $this->model->newQuery()->find($id);

        return $conversion?->delete() ?? false;
    }

    /**
     * @return Collection<int, UnitConversion>
     */
    public function getActiveForIngredient(?int $ingredientId): Collection
    {
        return $this->model->newQuery()
            ->with(['fromUnit', 'toUnit'])
            ->where('is_active', true)
            ->where(function ($query) use ($ingredientId) {
                $query->whereNull('ingredient_id');

                if ($ingredientId !== null) {
                    $query->orWhere('ingredient_id', $ingredientId);
                }
            })
            ->get();
    }

    /**
     * @return Collection<int, UnitConversion>
     */
    public function getAllActive(): Collection
    {
        return $this->model->newQuery()
            ->where('is_active', true)
            ->get();
    }

    /**
     * @param  list<int>  $ingredientIds
     * @return Collection<int, UnitConversion>
     */
    public function getActiveForIngredients(array $ingredientIds): Collection
    {
        return $this->model->newQuery()
            ->with(['fromUnit', 'toUnit'])
            ->where('is_active', true)
            ->where(function ($query) use ($ingredientIds): void {
                $query->whereNull('ingredient_id');

                if ($ingredientIds !== []) {
                    $query->orWhereIn('ingredient_id', $ingredientIds);
                }
            })
            ->get();
    }

    /**
     * @param  list<int>  $conversionIds
     * @return Collection<int, UnitConversion>
     */
    public function lockShared(array $conversionIds): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $conversionIds)));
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
