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
  const materialSearchResults = ref<ModifierLookupMaterial[]>([]);
  const units = ref<ModifierLookupUnit[]>([]);
  const variants = ref<ModifierLookupVariant[]>([]);
  const result = ref<ModifierSimulation | null>(null);

  const isLoading = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});
  const isLoadingLookups = ref<boolean>(false);
  const lookupError = ref<string | null>(null);
  const materialSearchLoading = ref<boolean>(false);
  const materialSearchError = ref<string | null>(null);
  const materialHasMore = ref<boolean>(false);
  const materialPage = ref<number>(1);
  const materialSearchQuery = ref<string>('');
  let materialController: AbortController | null = null;
  let materialRequestToken = 0;

  const mergeMaterials = (list: ModifierLookupMaterial[]): ModifierLookupMaterial[] => {
    const existing = new Map(materials.value.map((material) => [material.id, material]));
    list.forEach((material) => existing.set(material.id, material));
    materials.value = [...existing.values()];
    return materials.value;
  };

  const searchMaterials = async (
    search = '',
    page = 1,
    append = false,
  ): Promise<void> => {
    materialSearchQuery.value = search;
    materialPage.value = page;

    if (!append) {
      materialController?.abort();
      materialController = new AbortController();
    }

    const controller = materialController ?? new AbortController();
    const token = ++materialRequestToken;
    materialSearchLoading.value = true;
    materialSearchError.value = null;

    try {
      const response = await modifierApi.getMaterials(
        {
          ...(search.trim() !== '' ? { search: search.trim() } : {}),
          sort: 'name_asc',
          per_page: 15,
          page,
        },
        { signal: controller.signal },
      );

      if (token !== materialRequestToken) return;

      const list = response.data.data as ModifierLookupMaterial[];
      const meta = (response.data as { meta?: { current_page?: number; last_page?: number } }).meta;
      mergeMaterials(list);
      materialSearchResults.value = append
        ? [
            ...materialSearchResults.value,
            ...list.filter(
              (material) =>
                !materialSearchResults.value.some((existing) => existing.id === material.id),
            ),
          ]
        : list;
      materialHasMore.value = meta !== undefined && meta.current_page !== undefined && meta.last_page !== undefined
        ? meta.current_page < meta.last_page
        : list.length >= 15;
    } catch (error: unknown) {
      if (
        (typeof error === 'object' && error !== null && 'code' in error
          && (error as { code?: string }).code === 'ERR_CANCELED')
        || (error instanceof Error && error.name === 'CanceledError')
      ) {
        return;
      }

      if (token === materialRequestToken) {
        materialSearchError.value = getErrorMessage(error, 'Gagal memuat bahan.');
      }
    } finally {
      if (token === materialRequestToken) {
        materialSearchLoading.value = false;
      }
    }
  };

  const loadMoreMaterials = async (): Promise<void> => {
    if (!materialHasMore.value || materialSearchLoading.value) return;

    await searchMaterials(materialSearchQuery.value, materialPage.value + 1, true);
  };

  const resolveMaterials = async (ids: number[]): Promise<void> => {
    const missing = [...new Set(ids)].filter(
      (id) => id > 0 && !materials.value.some((material) => material.id === id),
    );

    if (missing.length === 0) return;

    try {
      const response = await modifierApi.getMaterials({
        ids: missing,
        per_page: 100,
        sort: 'name_asc',
      });
      mergeMaterials(response.data.data as ModifierLookupMaterial[]);
    } catch {
      // Unresolved labels fall back to "#id" in the combobox.
    }
  };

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
          ? modifierApi.getMaterials({ per_page: 15, sort: 'name_asc', page: 1 }).then((response) => {
              const list = response.data.data as ModifierLookupMaterial[];
              mergeMaterials(list);
              materialSearchResults.value = list;
              materialHasMore.value = false;
              materialPage.value = 1;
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
    materialSearchResults,
    materialSearchLoading,
    materialSearchError,
    materialHasMore,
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
    searchMaterials,
    loadMoreMaterials,
    resolveMaterials,
    simulate,
    reset,
  };
});
