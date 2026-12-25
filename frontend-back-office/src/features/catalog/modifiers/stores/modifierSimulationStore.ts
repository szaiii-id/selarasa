import { defineStore } from 'pinia';
import { ref } from 'vue';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  ModifierLookupMaterial,
  ModifierLookupUnit,
  ModifierLookupVariant,
  ModifierSimulation,
  ModifierSimulationPayload,
} from '../types/modifier';

interface ProductRow {
  id: number;
  name: string;
  variants?: { id: number; name: string; sku: string }[];
}

/**
 * Simulator state: the variant + option lookups and the last simulation.
 * Nothing is cached across pages; each open re-reads the masters.
 */
export const useModifierSimulationStore = defineStore('modifierSimulation', () => {
  const materials = ref<ModifierLookupMaterial[]>([]);
  const units = ref<ModifierLookupUnit[]>([]);
  const variants = ref<ModifierLookupVariant[]>([]);
  const result = ref<ModifierSimulation | null>(null);

  const isLoading = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});
  const isLoadingLookups = ref<boolean>(false);
  const lookupError = ref<string | null>(null);

  const clearErrors = (): void => {
    errorMessage.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    if (isApiError(error) && error.response?.status === 422) {
      validationErrors.value =
        (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const fetchMaterials = async (search = ''): Promise<void> => {
    try {
      const response = await modifierApi.getMaterials({
        search: search || undefined,
        per_page: 100,
      });
      materials.value = response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch raw materials.');
    }
  };

  const fetchUnits = async (): Promise<void> => {
    try {
      const response = await modifierApi.getUnits({ all: 'true' });
      units.value = response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch units.');
    }
  };

  /**
   * Rule-editor lookups: load materials and units together, expose explicit
   * loading/error state so the dialog can disable Add rule and offer Retry.
   */
  const fetchLookups = async (force = false): Promise<boolean> => {
    const shouldFetchMaterials = force || materials.value.length === 0;
    const shouldFetchUnits = force || units.value.length === 0;

    if (!shouldFetchMaterials && !shouldFetchUnits) {
      lookupError.value = null;
      return true;
    }

    isLoadingLookups.value = true;
    lookupError.value = null;

    try {
      const results = await Promise.allSettled([
        shouldFetchMaterials
          ? modifierApi.getMaterials({ per_page: 100 }).then((response) => {
              materials.value = response.data.data;
            })
          : Promise.resolve(),
        shouldFetchUnits
          ? modifierApi.getUnits({ all: 'true' }).then((response) => {
              units.value = response.data.data;
            })
          : Promise.resolve(),
      ]);

      const failed = results.find(
        (result): result is PromiseRejectedResult => result.status === 'rejected',
      );

      if (failed) {
        lookupError.value = getErrorMessage(failed.reason, 'Failed to load recipe rule lookups.');
        return false;
      }

      return true;
    } catch (error: unknown) {
      lookupError.value = getErrorMessage(error, 'Failed to load recipe rule lookups.');
      return false;
    } finally {
      isLoadingLookups.value = false;
    }
  };

  const fetchVariants = async (search = ''): Promise<void> => {
    try {
      const response = await modifierApi.getProducts({
        search: search || undefined,
        per_page: 100,
      });

      variants.value = (response.data.data as ProductRow[]).flatMap((product) =>
        (product.variants ?? []).map((variant) => ({
          id: variant.id,
          product_id: product.id,
          product_name: product.name,
          name: variant.name,
          sku: variant.sku,
        })),
      );
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch product variants.');
    }
  };

  const simulate = async (payload: ModifierSimulationPayload): Promise<ModifierSimulation | null> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await modifierApi.simulate(payload);
      result.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to simulate the modifier combination.');
      return null;
    } finally {
      isLoading.value = false;
    }
  };

  const reset = (): void => {
    result.value = null;
    clearErrors();
  };

  return {
    materials,
    units,
    variants,
    result,
    isLoading,
    errorMessage,
    validationErrors,
    isLoadingLookups,
    lookupError,
    clearErrors,
    fetchMaterials,
    fetchUnits,
    fetchLookups,
    fetchVariants,
    simulate,
    reset,
  };
});
