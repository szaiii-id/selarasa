<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ModifierOptionRepositoryInterface;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use Illuminate\Database\Eloquent\Collection;

/**
 * Persistence of modifier options and their replace-all recipe rules.
 *
 * Option lookups require a live parent group, so options of a soft-deleted
 * group are treated as gone instead of surfacing through a stale FK.
 */
class ModifierOptionRepository implements ModifierOptionRepositoryInterface
{
    public function __construct(
        protected ModifierOption $model
    ) {}

    public function findById(int $id): ?ModifierOption
    {
        return $this->model->newQuery()
            ->withCount('rules')
            ->with(['modifierGroup', 'outletSettings'])
            ->whereHas('modifierGroup')
            ->find($id);
    }

    public function findWithRules(int $id): ?ModifierOption
    {
        return $this->model->newQuery()
            ->with([
                'modifierGroup',
                'outletSettings',
                'rules.unit',
                'rules.targetRawMaterial',
                'rules.replacementRawMaterial',
            ])
            ->whereHas('modifierGroup')
            ->find($id);
    }

    public function lockById(int $id): ?ModifierOption
    {
        return $this->model->newQuery()
            ->whereHas('modifierGroup')
            ->lockForUpdate()
            ->find($id);
    }

    public function groupIdOf(int $optionId): ?int
    {
        $groupId = $this->model->newQuery()
            ->whereKey($optionId)
            ->value('modifier_group_id');

        return $groupId !== null ? (int) $groupId : null;
    }

    public function createForGroup(ModifierGroup $group, array $data): ModifierOption
    {
        // Refresh so database defaults (version, price delta, flags) are
        // loaded before the outlet row is seeded from the template.
        return $group->options()->create($data)->refresh();
    }

    public function update(ModifierOption $option, array $data): bool
    {
        return $option->update($data);
    }

    public function delete(ModifierOption $option): bool
    {
        return (bool) $option->delete();
    }

    public function existsLiveNameInGroup(int $groupId, string $name, ?int $exceptId = null): bool
    {
        return $this->model->newQuery()
            ->where('modifier_group_id', $groupId)
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    public function rules(ModifierOption $option): Collection
    {
        return $option->rules()
            ->with(['unit', 'targetRawMaterial', 'replacementRawMaterial'])
            ->orderBy('id')
            ->get();
    }

    public function replaceRules(ModifierOption $option, array $rows): void
    {
        $option->rules()->delete();

        if ($rows !== []) {
            $option->rules()->createMany($rows);
        }
    }
}
