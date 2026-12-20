import { defineStore } from 'pinia';
import { ref } from 'vue';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  OutletSettingsPayload,
  ProductVariant,
  VariantPayload,
} from '@/features/catalog/products/types/product';

const CONFLICT_FALLBACK =
  'This variant change conflicts with the catalog rules. Transfer the default flag first.';

export const useProductVariantStore = defineStore('productVariant', () => {
  // ==========================================
  // STATE
  // ==========================================
  const variants = ref<ProductVariant[]>([]);
  const isLoading = ref<boolean>(false);
  const pendingRequests = ref<number>(0);

  const beginRequest = (): void => {
    pendingRequests.value += 1;
    isLoading.value = true;
  };

  const endRequest = (): void => {
    pendingRequests.value = Math.max(0, pendingRequests.value - 1);
    isLoading.value = pendingRequests.value > 0;
  };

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

    const status = isApiError(error) ? error.response?.status : undefined;
    errorStatus.value = status ?? null;
    errorMessage.value =
      status === 409
        ? getErrorMessage(error, CONFLICT_FALLBACK)
        : getErrorMessage(error, fallback);
  };

  // ==========================================
  // READ
  // ==========================================
  const fetchVariants = async (productId: number): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await catalogProductApi.getVariants(productId);
      variants.value = response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch product variants.');
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // WRITE
  // ==========================================
  /**
   * Drop the loaded rows, e.g. when the panel switches to another product so
   * the previous product's variants never flash under the new title.
   */
  const clearVariants = (): void => {
    variants.value = [];
  };

  const createVariant = async (
    productId: number,
    payload: VariantPayload,
  ): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogProductApi.createVariant(productId, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to create the variant.');
      return false;
    } finally {
      endRequest();
    }
  };

  const updateVariant = async (
    productId: number,
    variantId: number,
    payload: Partial<VariantPayload>,
  ): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogProductApi.updateVariant(productId, variantId, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to update the variant.');
      return false;
    } finally {
      endRequest();
    }
  };

  const deleteVariant = async (productId: number, variantId: number): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogProductApi.deleteVariant(productId, variantId);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete the variant.');
      return false;
    } finally {
      endRequest();
    }
  };

  /**
   * Save the current outlet's price/availability for a variant.
   *
   * The row is scoped to the outlet by the backend (OutletContext), so no
   * outlet id is sent from the client. The page reloads the variants after a
   * success, which also refreshes `effectively_available`.
   */
  const updateOutletSettings = async (
    variantId: number,
    payload: OutletSettingsPayload,
  ): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogProductApi.updateOutletSettings(variantId, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to update the outlet settings.');
      return false;
    } finally {
      endRequest();
    }
  };

  return {
    // State
    variants,
    isLoading,
    errorMessage,
    errorStatus,
    validationErrors,
    // Actions
    clearErrors,
    clearVariants,
    fetchVariants,
    createVariant,
    updateVariant,
    deleteVariant,
    updateOutletSettings,
  };
});
