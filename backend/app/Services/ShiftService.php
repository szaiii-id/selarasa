<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ShiftRepositoryInterface;
use App\Models\Shift;
use App\Support\OutletContext;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ShiftService
{
    /**
     * Define the cache Time-To-Live (TTL) in seconds.
     * 86400 seconds = 24 hours (Master data rarely changes).
     */
    protected const CACHE_TTL = 86400;

    /**
     * Inject the ShiftRepositoryInterface.
     */
    public function __construct(
        protected ShiftRepositoryInterface $shiftRepository,
        protected ?OutletContext $outletContext = null,
    ) {}

    /**
     * Get all master shifts with enterprise-grade caching and rehydration.
     */
    public function getAllShifts(?int $outletId = null): Collection
    {
        $cacheKey = $outletId !== null ? "shifts:all:outlet:{$outletId}" : 'shifts:all';

        /** @var array<int, array<string, mixed>> $cachedShiftsData */
        $cachedShiftsData = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($outletId): array {
            $shifts = $outletId !== null
                ? $this->shiftRepository->getAllByOutlet($outletId)
                : $this->shiftRepository->getAll();

            return $shifts->map->toArray()->all();
        });

        $rehydratedShifts = array_map(function (array $shiftData): Shift {
            $shift = new Shift;
            $shift->setRawAttributes($shiftData, true);
            $shift->exists = true;
            $shift->wasRecentlyCreated = false;

            return $shift;
        }, $cachedShiftsData);

        return new Collection($rehydratedShifts);
    }

    public function getActiveShifts(?int $outletId = null): Collection
    {
        $cacheKey = $outletId !== null ? "shifts:active:outlet:{$outletId}" : 'shifts:active';

        /** @var array<int, array<string, mixed>> $cachedShiftsData */
        $cachedShiftsData = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($outletId): array {
            if ($outletId !== null) {
                $shifts = $this->shiftRepository->getActiveShiftsByOutlet($outletId);
            } else {
                $shifts = $this->shiftRepository->getActiveShifts();
            }

            return $shifts->map->toArray()->all();
        });

        $rehydratedShifts = array_map(function (array $shiftData): Shift {
            $shift = new Shift;
            $shift->setRawAttributes($shiftData, true);
            $shift->exists = true;
            $shift->wasRecentlyCreated = false;

            return $shift;
        }, $cachedShiftsData);

        return new Collection($rehydratedShifts);
    }

    /**
     * Retrieve a fresh shift instance directly from the database.
     * CRITICAL: Used specifically for mutations to prevent race conditions.
     *
     * @throws ModelNotFoundException
     */
    protected function getFreshShift(int $id): Shift
    {
        $shift = $this->shiftRepository->findById($id);

        if (! $shift) {
            throw new ModelNotFoundException("Shift schedule with ID {$id} not found.");
        }

        return $shift;
    }

    /**
     * Create a new master shift schedule.
     * Cache is automatically cleared by ShiftObserver.
     *
     * @throws Exception
     */
    public function createShift(array $data): Shift
    {
        if (! isset($data['outlet_id'])) {
            $context = $this->outletContext ?? null;
            $data['outlet_id'] = $context !== null ? $context->id() : 1;
        }

        try {
            return DB::transaction(fn () => $this->shiftRepository->create($data));
        } catch (Exception $e) {
            Log::error('Failed to create shift schedule: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * Update an existing shift schedule.
     * Cache is automatically cleared by ShiftObserver.
     *
     * @throws Exception
     */
    public function updateShift(int $id, array $data): Shift
    {
        $shift = $this->getFreshShift($id);

        $context = $this->outletContext;

        if ($context !== null && (int) $shift->outlet_id !== $context->id()) {
            throw new ConflictHttpException('outlet_context_mismatch');
        }

        try {
            return DB::transaction(function () use ($shift, $data) {
                $this->shiftRepository->update($shift, $data);

                return $this->getFreshShift($shift->id);
            });
        } catch (Exception $e) {
            Log::error("Failed to update shift schedule ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }

    /**
     * Delete a master shift schedule.
     * Cache is automatically cleared by ShiftObserver.
     *
     * @throws Exception
     */
    public function deleteShift(int $id): bool
    {
        $shift = $this->getFreshShift($id);

        $context = $this->outletContext;

        if ($context !== null && (int) $shift->outlet_id !== $context->id()) {
            throw new ConflictHttpException('outlet_context_mismatch');
        }

        try {
            return $this->shiftRepository->delete($shift);
        } catch (QueryException $e) {
            Log::error("Database error while deleting shift ID {$id}: ".$e->getMessage());

            if ($e->getCode() === '23503') {
                throw new ConflictHttpException('Cannot delete this shift schedule because it is associated with existing cashier session records. Consider deactivating it instead.');
            }

            throw $e;
        } catch (Exception $e) {
            Log::error("Failed to delete shift schedule ID {$id}: ".$e->getMessage());
            throw $e;
        }
    }
}
