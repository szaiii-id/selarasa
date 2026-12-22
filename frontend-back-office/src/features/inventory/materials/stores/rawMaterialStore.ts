import { defineStore } from 'pinia';
import { ref } from 'vue';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { extractAffectedVariants, type AffectedVariant } from '@/shared/utils/affectedVariants';
import type {
  RawMaterial,
  RawMaterialPayload,
  RawMaterialFilters,
  ValuationSummary,
} from '@/features/inventory/types/inventory';

/**
 * Pagination metadata shape (dipakai internal).
 */
interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export const useRawMaterialStore = defineStore('rawMaterial', () => {
  // ==========================================
  // STATE
  // ==========================================
  const materials = ref<RawMaterial[]>([]);
  const isLoading = ref<boolean>(false);

  /**
   * List-loading error, kept apart from `errorMessage` (mutations): a
   * debounced refetch must never wipe the 409 that drives the table's
   * retry state.
   */
  const fetchError = ref<string | null>(null);
  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});
  /** Variants behind a 409 `affected_variants` conflict (recipe still in use). */
  const affectedVariants = ref<AffectedVariant[]>([]);

  // Ringkasan valuasi outlet (admin/manager saja).
  const valuationSummary = ref<ValuationSummary | null>(null);
  const isLoadingValuation = ref<boolean>(false);
  const valuationErrorMessage = ref<string | null>(null);

  const pagination = ref<PaginationMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    fetchError.value = null;
    errorMessage.value = null;
    validationErrors.value = {};
    affectedVariants.value = [];
  };

  // ==========================================
  // ACTIONS
  // ==========================================

  const fetchMaterials = async (
    filters: RawMaterialFilters = {}
  ): Promise<void> => {
    isLoading.value = true;
    fetchError.value = null;

    try {
      const response = await inventoryApi.getMaterials(filters);
      materials.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      fetchError.value = getErrorMessage(error, 'Failed to fetch raw materials.');
    } finally {
      isLoading.value = false;
    }
  };

  const fetchMaterialById = async (
    id: number
  ): Promise<RawMaterial | null> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await inventoryApi.getMaterialById(id);
      return response.data.data;
    } catch (error: unknown) {
      errorMessage.value =
        getErrorMessage(error, 'Failed to fetch raw material details.');
      return null;
    } finally {
      isLoading.value = false;
    }
  };

  const createMaterial = async (
    payload: RawMaterialPayload
  ): Promise<RawMaterial | null> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await inventoryApi.createMaterial(payload);
      return response.data.data;
    } catch (error: unknown) {
      affectedVariants.value = extractAffectedVariants(error);
      if (isApiError(error) && error.response?.status === 422) {
        validationErrors.value = (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      } else {
        errorMessage.value = getErrorMessage(error, 'Failed to create raw material.');
      }
      return null;
    } finally {
      isLoading.value = false;
    }
  };

  /**
   * Total valuasi outlet default. Dipanggil hanya untuk admin/manager:
   * backend menolak role inventory dan UI tidak menampilkan nilainya.
   */
  const fetchValuationSummary = async (): Promise<void> => {
    isLoadingValuation.value = true;
    valuationErrorMessage.value = null;

    try {
      const response = await inventoryApi.getValuationSummary();
      valuationSummary.value = response.data.data;
    } catch (error: unknown) {
      valuationSummary.value = null;
      valuationErrorMessage.value = getErrorMessage(
        error,
        'Failed to fetch inventory valuation.'
      );
    } finally {
      isLoadingValuation.value = false;
    }
  };

  const updateMaterial = async (
    id: number,
    payload: RawMaterialPayload
  ): Promise<boolean> => {
    isLoading.value = true;
    clearErrors();

    try {
      await inventoryApi.updateMaterial(id, payload);
      return true;
    } catch (error: unknown) {
      affectedVariants.value = extractAffectedVariants(error);
      if (isApiError(error) && error.response?.status === 422) {
        validationErrors.value = (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      } else {
        errorMessage.value = getErrorMessage(error, 'Failed to update raw material.');
      }
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  return {
    // State
    materials,
    isLoading,
    fetchError,
    errorMessage,
    validationErrors,
    affectedVariants,
    pagination,
    valuationSummary,
    isLoadingValuation,
    valuationErrorMessage,
    // Actions
    clearErrors,
    fetchMaterials,
    fetchMaterialById,
    fetchValuationSummary,
    createMaterial,
    updateMaterial,
  };
});