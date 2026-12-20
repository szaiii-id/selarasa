<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface UnitConversionRepositoryInterface
{
    /**
     * Get conversions with optional filtering and pagination.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a conversion by its ID.
     */
    public function findById(int $id): ?UnitConversion;

    /**
     * Create a new conversion.
     */
    public function create(array $data): UnitConversion;

    /**
     * Update an existing conversion.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete a conversion.
     */
    public function delete(int $id): bool;

    /**
     * Active edges that apply to an ingredient: global rules plus the
     * ingredient-specific rules (null = global rules only).
     *
     * @return Collection<int, UnitConversion>
     */
    public function getActiveForIngredient(?int $ingredientId): Collection;

    /**
     * Every active edge, regardless of scope (used for cycle detection).
     *
     * @return Collection<int, UnitConversion>
     */
    public function getAllActive(): Collection;
}
