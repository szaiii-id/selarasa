<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\RawMaterial;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface RawMaterialRepositoryInterface
{
    /**
     * Get all raw materials with optional filtering and relations.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a raw material by its ID.
     */
    public function findById(int $id): ?RawMaterial;

    /**
     * Find a raw material by its SKU.
     */
    public function findBySku(string $sku): ?RawMaterial;

    /**
     * Create a new raw material.
     */
    public function create(array $data): RawMaterial;

    /**
     * Update an existing raw material.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete a raw material.
     */
    public function delete(int $id): bool;

    /**
     * Get raw materials that are at or below their minimum stock level.
     */
    public function getLowStockMaterials(): Collection;

    /**
     * Shared-lock the given materials in ascending id order. Soft-deleted
     * rows are included so the recipe write path can re-check state after
     * the locks are held (closes the FK KEY SHARE vs FOR NO KEY UPDATE gap).
     *
     * @param  list<int>  $materialIds
     * @return Collection<int, RawMaterial>
     */
    public function lockShared(array $materialIds): Collection;
}
