<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\Shift;
use Illuminate\Database\Eloquent\Collection;

interface ShiftRepositoryInterface
{
    /**
     * Get all master shifts.
     */
    public function getAll(): Collection;

    /**
     * Get all master shifts for an outlet.
     */
    public function getAllByOutlet(int $outletId): Collection;

    /**
     * Get all active shifts (for POS auto-suggestion).
     */
    public function getActiveShifts(): Collection;

    /**
     * Get all active shifts for an outlet.
     */
    public function getActiveShiftsByOutlet(int $outletId): Collection;

    /**
     * Find a shift by its ID.
     */
    public function findById(int $id): ?Shift;

    /**
     * Create a new master shift.
     */
    public function create(array $data): Shift;

    /**
     * Update an existing shift.
     */
    public function update(Shift $shift, array $data): bool;

    /**
     * Delete a shift.
     */
    public function delete(Shift $shift): bool;
}
