<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\RawMaterialCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface RawMaterialCategoryRepositoryInterface
{
    /**
     * Get all raw material categories with optional filtering.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a raw material category by its ID.
     */
    public function findById(int $id): ?RawMaterialCategory;

    /**
     * Create a new raw material category.
     */
    public function create(array $data): RawMaterialCategory;

    /**
     * Update an existing raw material category.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete a raw material category.
     */
    public function delete(int $id): bool;
}
