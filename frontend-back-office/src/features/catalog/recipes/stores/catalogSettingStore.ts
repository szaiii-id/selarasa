import { defineStore } from 'pinia';
import { ref } from 'vue';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  CatalogSetting,
  CatalogSettingPayload,
} from '@/features/catalog/recipes/types/recipe';

export const useCatalogSettingStore = defineStore('catalogSetting', () => {
  // ==========================================
  // STATE
  // ==========================================
  const setting = ref<CatalogSetting | null>(null);
  const isLoading = ref<boolean>(false);
  const isSaving = ref<boolean>(false);
  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    if (isApiError(error) && error.response?.status === 422) {
      validationErrors.value =
        (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      return;
    }

    errorStatus.value = isApiError(error) ? (error.response?.status ?? null) : null;
    errorMessage.value = getErrorMessage(error, fallback);
  };

  // ==========================================
  // READ / WRITE
  // ==========================================
  const fetchSetting = async (): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await recipeApi.getCatalogSetting();
      setting.value = response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat target food cost.');
    } finally {
      isLoading.value = false;
    }
  };

  const saveSetting = async (payload: CatalogSettingPayload): Promise<boolean> => {
    isSaving.value = true;
    clearErrors();

    try {
      const response = await recipeApi.updateCatalogSetting(payload);
      setting.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menyimpan target food cost.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    // State
    setting,
    isLoading,
    isSaving,
    errorMessage,
    errorStatus,
    validationErrors,
    // Actions
    clearErrors,
    fetchSetting,
    saveSetting,
  };
});
