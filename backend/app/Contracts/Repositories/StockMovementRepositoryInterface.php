<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface StockMovementRepositoryInterface
{
    /**
     * Get all stock movements with optional filtering (date, type, etc.).
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Get stock movements for a specific raw material.
     */
    public function getByRawMaterialId(int $rawMaterialId, ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a stock movement by its ID.
     */
    public function findById(int $id): ?StockMovement;

    /**
     * Find a movement by ID and lock the row for the rest of the transaction.
     */
    public function lockById(int $id): ?StockMovement;

    /**
     * Cost trail of one material, newest first, with optional date filters.
     */
    public function getCostHistory(int $rawMaterialId, array $filters = [], ?int $perPage = null): LengthAwarePaginator;

    /**
     * Record a new stock movement (In, Out, Adjustment).
     * Note: Update or Delete is intentionally omitted to maintain audit trail integrity.
     */
    public function create(array $data): StockMovement;

    /**
     * Find a movement by its (optional) Idempotency-Key.
     */
    public function findByIdempotencyKey(string $key): ?StockMovement;

    /**
     * Unit cost of the latest costed purchase for a material at an outlet.
     */
    public function lastPurchaseUnitCost(int $rawMaterialId, int $outletId): ?string;
}
