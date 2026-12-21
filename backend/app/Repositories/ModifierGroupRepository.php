<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ModifierGroupRepositoryInterface;
use App\Models\ModifierGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Persistence of global modifier groups and their outlet-scoped relation
 * counts. Soft-deleted groups never leave the query.
 */
class ModifierGroupRepository implements ModifierGroupRepositoryInterface
{
    public function __construct(
        protected ModifierGroup $model
    ) {}

    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator
    {
        $query = $this->model->newQuery()
            ->withCount(['options', 'products']);

        if (! empty($filters['search'])) {
            $query->where('name', 'ilike', '%'.$filters['search'].'%');
        }

        if (isset($filters['selection_type']) && $filters['selection_type'] !== '') {
            $query->where('selection_type', (string) $filters['selection_type']);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $query->ordered();

        return $perPage !== null ? $query->paginate($perPage) : $query->get();
    }

    public function findDetail(int $id): ?ModifierGroup
    {
        return $this->model->newQuery()
            ->withCount(['options', 'products'])
            ->with([
                'options' => function (HasMany $query): void {
                    $query->withCount('rules')
                        ->with('outletSettings')
                        ->ordered();
                },
            ])
            ->find($id);
    }

    public function findById(int $id): ?ModifierGroup
    {
        return $this->model->newQuery()->find($id);
    }

    public function lockById(int $id): ?ModifierGroup
    {
        return $this->model->newQuery()->lockForUpdate()->find($id);
    }

    public function create(array $data): ModifierGroup
    {
        // Refresh so database defaults (version, flags) are part of the
        // resource instead of coming back as null attributes.
        return $this->model->newQuery()->create($data)->refresh();
    }

    public function update(ModifierGroup $group, array $data): bool
    {
        return $group->update($data);
    }

    public function delete(ModifierGroup $group): bool
    {
        return (bool) $group->delete();
    }

    public function existsLiveName(string $name, ?int $exceptId = null): bool
    {
        return $this->model->newQuery()
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    public function countOptions(int $groupId): int
    {
        $group = $this->model->newQuery()
            ->whereKey($groupId)
            ->withCount('options')
            ->first();

        return $group !== null ? (int) $group->options_count : 0;
    }
}
