<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\ShiftRepositoryInterface;
use App\Models\Shift;
use Illuminate\Database\Eloquent\Collection;

class ShiftRepository implements ShiftRepositoryInterface
{
    /**
     * Get all master shifts.
     */
    public function getAll(): Collection
    {
        return Shift::orderBy('start_time')->get();
    }

    public function getAllByOutlet(int $outletId): Collection
    {
        return Shift::where('outlet_id', $outletId)->orderBy('start_time')->get();
    }

    /**
     * Get all active shifts (for POS auto-suggestion).
     */
    public function getActiveShifts(): Collection
    {
        return Shift::active()->orderBy('start_time')->get();
    }

    public function getActiveShiftsByOutlet(int $outletId): Collection
    {
        return Shift::active()->where('outlet_id', $outletId)->orderBy('start_time')->get();
    }

    /**
     * Find a shift by its ID.
     */
    public function findById(int $id): ?Shift
    {
        return Shift::find($id);
    }

    /**
     * Create a new master shift.
     */
    public function create(array $data): Shift
    {
        return Shift::create($data);
    }

    /**
     * Update an existing shift.
     */
    public function update(Shift $shift, array $data): bool
    {
        return $shift->update($data);
    }

    /**
     * Delete a shift.
     */
    public function delete(Shift $shift): bool
    {
        return $shift->delete();
    }
}
