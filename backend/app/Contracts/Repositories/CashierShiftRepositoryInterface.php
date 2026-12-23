<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\CashierShift;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface CashierShiftRepositoryInterface
{
    /**
     * Find an open shift session for a specific user.
     *
     * @param  string  $userId  (UUID)
     */
    public function findOpenShiftByUser(string $userId): ?CashierShift;

    /**
     * Find any currently open shift by its ID.
     */
    public function findOpenShiftById(int $id): ?CashierShift;

    /**
     * Get paginated shift history with optional filters.
     */
    public function paginateHistory(int $perPage = 15, array $filters = []): LengthAwarePaginator;

    /**
     * Start/Open a new shift session.
     */
    public function create(array $data): CashierShift;

    /**
     * Close or update an existing shift session.
     */
    public function update(CashierShift $cashierShift, array $data): bool;

    /**
     * Create a new handover record for a shift session.
     */
    public function createHandoverRecord(array $data): void;

    /**
     * Find an open shift by its ID and lock it for update.
     */
    public function findOpenShiftByIdWithLock(int $id): ?CashierShift;

    /**
     * Find any shift (including closed) by its ID and lock it for update.
     */
    public function findByIdWithLock(int $id): ?CashierShift;

    /**
     * Find any shift (including closed) by its ID.
     */
    public function findById(int $id): ?CashierShift;
}
