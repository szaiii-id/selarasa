<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface ProductCategoryRepositoryInterface
{
    /**
     * Get all product categories with optional filtering.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, ProductCategory>|LengthAwarePaginator
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a product category by its ID.
     */
    public function findById(int $id): ?ProductCategory;

    /**
     * Create a new product category.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ProductCategory;

    /**
     * Update an existing product category.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): bool;

    /**
     * Soft delete a product category.
     */
    public function delete(int $id): bool;

    /**
     * Whether the category still has (non-deleted) subcategories.
     */
    public function hasChildren(int $id): bool;
}
