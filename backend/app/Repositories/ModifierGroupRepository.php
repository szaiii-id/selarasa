<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ModifierGroupRepositoryInterface;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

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

    public function lockMany(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        if ($ids === []) {
            return new Collection;
        }

        return $this->model->newQuery()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function idsWithRecipeRules(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('modifier_recipe_rules')
            ->join('modifier_options', 'modifier_options.id', '=', 'modifier_recipe_rules.modifier_option_id')
            ->whereIn('modifier_options.modifier_group_id', $ids)
            ->whereNull('modifier_options.deleted_at')
            ->distinct()
            ->orderBy('modifier_options.modifier_group_id')
            ->pluck('modifier_options.modifier_group_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function activeOptionCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ModifierOption::query()
            ->whereIn('modifier_group_id', $ids)
            ->where('is_active', true)
            ->groupBy('modifier_group_id')
            ->selectRaw('modifier_group_id, count(*) as aggregate')
            ->pluck('aggregate', 'modifier_group_id')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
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
