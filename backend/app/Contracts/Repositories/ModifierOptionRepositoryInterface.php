<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ModifierRecipeRule;
use Illuminate\Database\Eloquent\Collection;

interface ModifierOptionRepositoryInterface
{
    /**
     * Live option whose group is still live, with outlet settings.
     */
    public function findById(int $id): ?ModifierOption;

    /**
     * Live option with its recipe rules and their material/unit relations.
     */
    public function findWithRules(int $id): ?ModifierOption;

    public function lockById(int $id): ?ModifierOption;

    /**
     * Group id of a live option, read before taking the group lock.
     */
    public function groupIdOf(int $optionId): ?int;

    /**
     * @param  array<string, mixed>  $data
     */
    public function createForGroup(ModifierGroup $group, array $data): ModifierOption;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ModifierOption $option, array $data): bool;

    public function delete(ModifierOption $option): bool;

    /**
     * Whether another live option in the group uses this name,
     * case-insensitively.
     */
    public function existsLiveNameInGroup(int $groupId, string $name, ?int $exceptId = null): bool;

    /**
     * @return Collection<int, ModifierRecipeRule>
     */
    public function rules(ModifierOption $option): Collection;

    /**
     * Replace every rule of the option in one write.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function replaceRules(ModifierOption $option, array $rows): void;
}
