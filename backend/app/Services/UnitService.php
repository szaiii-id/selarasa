<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Contracts\Repositories\UnitRepositoryInterface;
use App\Exceptions\UnitConversionNotAllowedException;
use App\Exceptions\UnitInUseException;
use App\Models\RawMaterial;
use App\Models\Unit;
use App\Models\UnitConversion;
use App\Services\Recipe\RecipeUsageGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class UnitService
{
    public function __construct(
        protected UnitRepositoryInterface $unitRepository,
        protected UnitConversionRepositoryInterface $conversionRepository,
        protected UnitConversionService $conversionService,
        protected RecipeUsageGuard $recipeUsageGuard,
        protected ModifierRuleUsageGuard $modifierRuleUsageGuard,
    ) {}

    // ==========================================
    // UNIT MASTER
    // ==========================================

    public function getPaginatedUnits(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);

        return $this->unitRepository->getAll($filters, $perPage);
    }

    /**
     * @return Collection<int, Unit>
     */
    public function getAllUnits(array $filters = []): Collection
    {
        return $this->unitRepository->getAll($filters);
    }

    public function getUnitById(int $id): Unit
    {
        $unit = $this->unitRepository->findById($id);

        if (! $unit) {
            throw new ModelNotFoundException("Unit with ID {$id} not found.");
        }

        return $unit;
    }

    public function createUnit(array $data): Unit
    {
        return $this->unitRepository->create($data);
    }

    public function updateUnit(int $id, array $data): Unit
    {
        $unit = $this->getUnitById($id);

        $dimensionChanged = isset($data['dimension']) && $data['dimension'] !== $unit->dimension;

        if ($dimensionChanged && $this->unitRepository->isInUse($unit)) {
            throw UnitInUseException::cannotChangeDimension($unit->code);
        }

        return DB::transaction(function () use ($id, $data, $unit, $dimensionChanged): Unit {
            // A rule's quantity is expressed in this unit's dimension.
            if ($dimensionChanged) {
                $this->modifierRuleUsageGuard->assertUnitUnused($unit, 'diubah dimensinya');
            }

            // A live recipe keeps the unit it converts from.
            if (array_key_exists('is_active', $data) && $unit->is_active && ! (bool) $data['is_active']) {
                $this->recipeUsageGuard->assertUnitCanBeDeactivated($unit);
                $this->modifierRuleUsageGuard->assertUnitUnused($unit, 'dinonaktifkan');
            }

            $this->unitRepository->update($id, $data);
            $this->conversionService->flushCache();

            return $this->getUnitById($id);
        });
    }

    public function deleteUnit(int $id): bool
    {
        $unit = $this->getUnitById($id);

        if ($this->unitRepository->isInUse($unit)) {
            throw UnitInUseException::cannotDelete($unit->code);
        }

        return DB::transaction(function () use ($id, $unit): bool {
            $this->recipeUsageGuard->assertUnitCanBeDeleted($unit);
            $this->modifierRuleUsageGuard->assertUnitUnused($unit, 'dihapus');

            $deleted = $this->unitRepository->delete($id);
            $this->conversionService->flushCache();

            return $deleted;
        });
    }

    /**
     * Units that can be used for a material, each with its factor to the
     * material's base unit. When no base unit is set yet (transition period)
     * every active unit is returned with a null factor.
     *
     * @return list<array<string, mixed>>
     */
    public function getValidUnitsForMaterial(RawMaterial $material): array
    {
        $baseUnit = $material->baseUnit;

        $units = $this->getAllUnits(['is_active' => 'true']);

        if ($baseUnit !== null && ! $units->contains('id', $baseUnit->id)) {
            $units->push($baseUnit);
        }

        return $units
            ->map(function (Unit $unit) use ($material, $baseUnit): array {
                $factor = null;

                if ($baseUnit !== null) {
                    try {
                        $factor = $this->conversionService->factor($unit, $baseUnit, $material->id);
                    } catch (UnitConversionNotAllowedException) {
                        $factor = null;
                    }
                }

                return [
                    'id' => $unit->id,
                    'code' => $unit->code,
                    'name' => $unit->name,
                    'dimension' => $unit->dimension,
                    'is_active' => $unit->is_active,
                    'is_base_unit' => $baseUnit?->id === $unit->id,
                    'is_default_purchase_unit' => $material->default_purchase_unit_id === $unit->id,
                    'is_default_recipe_unit' => $material->default_recipe_unit_id === $unit->id,
                    'factor_to_base' => $factor,
                ];
            })
            ->filter(fn (array $row): bool => $baseUnit === null
                || $row['is_base_unit'] === true
                || $row['factor_to_base'] !== null)
            ->values()
            ->all();
    }

    // ==========================================
    // UNIT CONVERSIONS
    // ==========================================

    public function getPaginatedConversions(int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        $perPage = max(1, $perPage);

        return $this->conversionRepository->getAll($filters, $perPage);
    }

    /**
     * @return Collection<int, UnitConversion>
     */
    public function getAllConversions(array $filters = []): Collection
    {
        return $this->conversionRepository->getAll($filters);
    }

    public function getConversionById(int $id): UnitConversion
    {
        $conversion = $this->conversionRepository->findById($id);

        if (! $conversion) {
            throw new ModelNotFoundException("Unit conversion with ID {$id} not found.");
        }

        return $conversion;
    }

    public function createConversion(array $data): UnitConversion
    {
        $from = $this->getUnitById((int) $data['from_unit_id']);
        $to = $this->getUnitById((int) $data['to_unit_id']);
        $ingredientId = isset($data['ingredient_id']) ? (int) $data['ingredient_id'] : null;

        $this->conversionService->assertDimensionsCompatible($from, $to, $ingredientId);
        $this->conversionService->assertNoCycle($from->id, $to->id, $ingredientId);

        $conversion = $this->conversionRepository->create($data);
        $this->conversionService->flushCache();

        return $this->getConversionById($conversion->id);
    }

    public function updateConversion(int $id, array $data): UnitConversion
    {
        $conversion = $this->getConversionById($id);

        $from = $this->getUnitById((int) $data['from_unit_id']);
        $to = $this->getUnitById((int) $data['to_unit_id']);

        $ingredientId = array_key_exists('ingredient_id', $data)
            ? ($data['ingredient_id'] !== null ? (int) $data['ingredient_id'] : null)
            : $conversion->ingredient_id;

        $this->conversionService->assertDimensionsCompatible($from, $to, $ingredientId);
        $this->conversionService->assertNoCycle($from->id, $to->id, $ingredientId, $conversion->id);

        return DB::transaction(function () use ($id, $data, $conversion): UnitConversion {
            // Recipes resolve their line unit through this graph; removing an
            // edge must not disconnect one of them.
            if (array_key_exists('is_active', $data) && $conversion->is_active && ! (bool) $data['is_active']) {
                $this->recipeUsageGuard->assertConversionCanBeRemoved($conversion);
                $this->modifierRuleUsageGuard->assertConversionCanBeRemoved($conversion);
            }

            $this->conversionRepository->update($id, $data);
            $this->conversionService->flushCache();

            return $this->getConversionById($id);
        });
    }

    public function deleteConversion(int $id): bool
    {
        $conversion = $this->getConversionById($id);

        return DB::transaction(function () use ($id, $conversion): bool {
            $this->recipeUsageGuard->assertConversionCanBeRemoved($conversion);
            $this->modifierRuleUsageGuard->assertConversionCanBeRemoved($conversion);

            $deleted = $this->conversionRepository->delete($id);
            $this->conversionService->flushCache();

            return $deleted;
        });
    }
}
