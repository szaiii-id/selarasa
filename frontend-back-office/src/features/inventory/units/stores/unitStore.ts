import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { extractAffectedVariants, type AffectedVariant } from '@/shared/utils/affectedVariants';
import { unitApi } from '../api/unitApi';
import type {
  MaterialUnitOption,
  Unit,
  UnitConversion,
  UnitConversionFilters,
  UnitConversionPayload,
  UnitFilters,
  UnitPayload,
} from '../types/unit';

/**
 * Store satuan & konversi.
 *
 * - `units`              : seluruh satuan (master, dipakai halaman & form bahan)
 * - `globalConversions`  : konversi dengan ingredient_id = null
 * - `ingredientConversions`: konversi milik bahan terpilih
 * - `materialUnits`      : unit valid untuk bahan terpilih + faktor ke satuan dasar
 */
export const useUnitStore = defineStore('unit', () => {
  // ==========================================
  // STATE
  // ==========================================
  const units = ref<Unit[]>([]);
  const globalConversions = ref<UnitConversion[]>([]);
  const ingredientConversions = ref<UnitConversion[]>([]);
  const materialUnits = ref<MaterialUnitOption[]>([]);
  const materialHasMovements = ref<boolean>(false);

  const isLoading = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});
  /** Varian yang memblokir perubahan satuan/konversi (409 affected_variants). */
  const affectedVariants = ref<AffectedVariant[]>([]);

  // ==========================================
  // COMPUTED
  // ==========================================
  const activeUnits = computed<Unit[]>(() => units.value.filter((unit) => unit.is_active));

  const unitById = computed<Map<number, Unit>>(
    () => new Map(units.value.map((unit) => [unit.id, unit]))
  );

  const baseUnitId = computed<number | null>(
    () => materialUnits.value.find((unit) => unit.is_base_unit)?.id ?? null
  );

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    validationErrors.value = {};
    affectedVariants.value = [];
  };

  const captureError = (error: unknown, fallback: string): void => {
    affectedVariants.value = extractAffectedVariants(error);

    if (isApiError(error) && error.response?.status === 422) {
      validationErrors.value =
        (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      return;
    }
    errorMessage.value = getErrorMessage(error, fallback);
  };

  // ==========================================
  // UNITS
  // ==========================================
  const fetchUnits = async (filters: UnitFilters = { all: 'true' }): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await unitApi.getUnits(filters);
      units.value = response.data.data;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Failed to fetch units.');
    } finally {
      isLoading.value = false;
    }
  };

  const createUnit = async (payload: UnitPayload): Promise<Unit | null> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await unitApi.createUnit(payload);
      return response.data.data;
    } catch (error: unknown) {
      captureError(error, 'Failed to create unit.');
      return null;
    } finally {
      isLoading.value = false;
    }
  };

  const updateUnit = async (id: number, payload: UnitPayload): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      await unitApi.updateUnit(id, payload);
      return true;
    } catch (error: unknown) {
      captureError(error, 'Failed to update unit.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const deleteUnit = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      await unitApi.deleteUnit(id);
      return true;
    } catch (error: unknown) {
      captureError(error, 'Failed to delete unit. It might still be in use.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  // ==========================================
  // UNIT CONVERSIONS
  // ==========================================
  const fetchGlobalConversions = async (): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const filters: UnitConversionFilters = { scope: 'global', all: 'true' };
      const response = await unitApi.getConversions(filters);
      globalConversions.value = response.data.data;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Failed to fetch global conversions.');
    } finally {
      isLoading.value = false;
    }
  };

  const fetchIngredientConversions = async (ingredientId: number): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const filters: UnitConversionFilters = { ingredient_id: ingredientId, all: 'true' };
      const response = await unitApi.getConversions(filters);
      ingredientConversions.value = response.data.data;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(
        error,
        'Failed to fetch material conversions.'
      );
    } finally {
      isLoading.value = false;
    }
  };

  const createConversion = async (
    payload: UnitConversionPayload
  ): Promise<UnitConversion | null> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await unitApi.createConversion(payload);
      return response.data.data;
    } catch (error: unknown) {
      captureError(error, 'Failed to create conversion.');
      return null;
    } finally {
      isLoading.value = false;
    }
  };

  const updateConversion = async (
    id: number,
    payload: UnitConversionPayload
  ): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      await unitApi.updateConversion(id, payload);
      return true;
    } catch (error: unknown) {
      captureError(error, 'Failed to update conversion.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const deleteConversion = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      await unitApi.deleteConversion(id);
      return true;
    } catch (error: unknown) {
      captureError(error, 'Failed to delete conversion.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  // ==========================================
  // MATERIAL CONTEXT (form bahan)
  // ==========================================
  /**
   * Muat unit valid untuk bahan + cek apakah bahan sudah punya
   * pergerakan stok (untuk mengunci Base Unit).
   */
  const fetchMaterialContext = async (materialId: number): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const [unitsResult, movementsResult] = await Promise.allSettled([
        unitApi.getMaterialUnits(materialId),
        inventoryApi.getMovements({ raw_material_id: materialId, per_page: 1 }),
      ]);

      if (unitsResult.status === 'fulfilled') {
        materialUnits.value = unitsResult.value.data.data;
      } else {
        materialUnits.value = [];
        errorMessage.value = getErrorMessage(
          unitsResult.reason,
          'Failed to load material units.'
        );
      }

      materialHasMovements.value =
        movementsResult.status === 'fulfilled' &&
        ((movementsResult.value.data.meta?.total ?? 0) as number) > 0;
    } finally {
      isLoading.value = false;
    }
  };

  const clearMaterialContext = (): void => {
    materialUnits.value = [];
    materialHasMovements.value = false;
  };

  return {
    // State
    units,
    globalConversions,
    ingredientConversions,
    materialUnits,
    materialHasMovements,
    isLoading,
    errorMessage,
    validationErrors,
    affectedVariants,
    // Computed
    activeUnits,
    unitById,
    baseUnitId,
    // Actions
    clearErrors,
    fetchUnits,
    createUnit,
    updateUnit,
    deleteUnit,
    fetchGlobalConversions,
    fetchIngredientConversions,
    createConversion,
    updateConversion,
    deleteConversion,
    fetchMaterialContext,
    clearMaterialContext,
  };
});
