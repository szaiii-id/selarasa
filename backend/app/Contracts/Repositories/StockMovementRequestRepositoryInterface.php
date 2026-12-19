<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\StockMovementRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface StockMovementRequestRepositoryInterface
{
    /**
     * Get pending/reviewed requests with optional filters.
     */
    public function getAll(array $filters = [], ?int $perPage = null): Collection|LengthAwarePaginator;

    /**
     * Find a request by its ID.
     */
    public function findById(int $id): ?StockMovementRequest;

    /**
     * Find and row-lock a request by its ID (inside a transaction).
     */
    public function lockById(int $id): ?StockMovementRequest;

    /**
     * Find a request by its (optional) Idempotency-Key.
     */
    public function findByIdempotencyKey(string $key): ?StockMovementRequest;

    /**
     * Store a pending request.
     */
    public function create(array $data): StockMovementRequest;

    /**
     * Update the review fields of a request.
     */
    public function update(StockMovementRequest $request, array $attributes): bool;
}
