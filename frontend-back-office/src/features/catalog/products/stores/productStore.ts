import { defineStore } from 'pinia';
import { ref } from 'vue';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { extractAffectedVariants, type AffectedVariant } from '@/shared/utils/affectedVariants';
import type {
  Product,
  ProductFilters,
  ProductPagination,
  ProductPayload,
  SaveProductResult,
} from '@/features/catalog/products/types/product';

const CONFLICT_FALLBACK =
  'This product is still referenced by other catalog data. Remove those references first.';

export const useProductStore = defineStore('product', () => {
  // ==========================================
  // STATE
  // ==========================================
  const products = ref<Product[]>([]);
  const isLoading = ref<boolean>(false);
  /** In-flight requests; the list and a save may overlap. */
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
  /** Varian yang memblokir perubahan stock_mode (409 affected_variants). */
  const affectedVariants = ref<AffectedVariant[]>([]);

  const pagination = ref<ProductPagination>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
    validationErrors.value = {};
    affectedVariants.value = [];
  };

  /**
   * Split an API failure into the two channels the UI reacts to:
   * 422 -> per-field validation errors, anything else -> general error
   * (a 409 conflict keeps the backend message and the status).
   */
  const handleError = (error: unknown, fallback: string): void => {
    affectedVariants.value = extractAffectedVariants(error);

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

  /**
   * Keep the list row in sync after an image upload/delete without refetching.
   */
  const patchImage = (productId: number, imageUrl: string | null): void => {
    const row = products.value.find((product) => product.id === productId);
    if (row) row.image_url = imageUrl;
  };

  // ==========================================
  // READ
  // ==========================================
  const fetchProducts = async (filters: ProductFilters = {}): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await catalogProductApi.getProducts(filters);

      products.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch menu products.');
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // WRITE
  // ==========================================
  /**
   * Create or update a product, then apply the staged image changes.
   *
   * The product save and the image upload are separate endpoints: when the
   * product is saved but the image fails, the result is still `ok` and the
   * failure is reported through `imageError` (never silently dropped).
   */
  const saveProduct = async (
    id: number | null,
    payload: ProductPayload,
    image: { file: File | null; remove: boolean } = { file: null, remove: false },
  ): Promise<SaveProductResult> => {
    beginRequest();
    clearErrors();

    try {
      let productId: number;

      if (id === null) {
        const response = await catalogProductApi.createProduct(payload);
        productId = response.data.data.id;
      } else {
        const response = await catalogProductApi.updateProduct(id, payload);
        productId = response.data.data.id;
      }

      try {
        if (image.file) {
          const response = await catalogProductApi.uploadProductImage(productId, image.file);
          patchImage(productId, response.data.data.image_url ?? null);
        } else if (image.remove) {
          const response = await catalogProductApi.deleteProductImage(productId);
          patchImage(productId, response.data.data.image_url ?? null);
        }
      } catch (error: unknown) {
        return {
          ok: true,
          imageError: getErrorMessage(error, 'The product photo could not be uploaded.'),
        };
      }

      return { ok: true, imageError: null };
    } catch (error: unknown) {
      handleError(error, 'Failed to save the product.');
      return { ok: false, imageError: null };
    } finally {
      endRequest();
    }
  };

  const deleteProduct = async (id: number): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogProductApi.deleteProduct(id);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete the product.');
      return false;
    } finally {
      endRequest();
    }
  };

  return {
    // State
    products,
    isLoading,
    errorMessage,
    errorStatus,
    validationErrors,
    affectedVariants,
    pagination,
    // Actions
    clearErrors,
    fetchProducts,
    saveProduct,
    deleteProduct,
  };
});
