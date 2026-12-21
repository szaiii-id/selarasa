<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\ModifierGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface ModifierGroupRepositoryInterface
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, ModifierGroup>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Group with its live options, outlet settings and counts.
     */
    public function findDetail(int $id): ?ModifierGroup;

    public function findById(int $id): ?ModifierGroup;

    public function lockById(int $id): ?ModifierGroup;

    /**
     * Lock groups by id in ascending order.
     *
     * @param  list<int>  $ids
     * @return Collection<int, ModifierGroup>
     */
    public function lockMany(array $ids): Collection;

    /**
     * Groups (among the given ids) that have at least one recipe rule.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function idsWithRecipeRules(array $ids): array;

    /**
     * Active (live) option count per group.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    public function activeOptionCounts(array $ids): array;

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ModifierGroup;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ModifierGroup $group, array $data): bool;

    public function delete(ModifierGroup $group): bool;

    /**
     * Whether another live group already uses this name, case-insensitively.
     */
    public function existsLiveName(string $name, ?int $exceptId = null): bool;

    public function countOptions(int $groupId): int;
}
