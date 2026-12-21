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
