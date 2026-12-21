<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Unit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface UnitRepositoryInterface
{
    /**
     * Get all units with optional filtering and pagination.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a unit by its ID.
     */
    public function findById(int $id): ?Unit;

    /**
     * Find a unit by its (uppercase) code.
     */
    public function findByCode(string $code): ?Unit;

    /**
     * Create a new unit.
     */
    public function create(array $data): Unit;

    /**
     * Update an existing unit.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete a unit.
     */
    public function delete(int $id): bool;

    /**
     * Whether any material or conversion still references the unit.
     */
    public function isInUse(Unit $unit): bool;

    /**
     * Shared-lock the given units in ascending id order.
     *
     * @param  list<int>  $unitIds
     * @return Collection<int, Unit>
     */
    public function lockShared(array $unitIds): Collection;
}
