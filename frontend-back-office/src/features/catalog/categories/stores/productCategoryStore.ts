import { defineStore } from 'pinia';
import { ref } from 'vue';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  ProductCategory,
  ProductCategoryFilters,
  ProductCategoryPagination,
  ProductCategoryPayload,
} from '@/features/catalog/categories/types/productCategory';

const CONFLICT_FALLBACK =
  'This category is still in use. Remove its subcategories or reassign its products first.';

export const useProductCategoryStore = defineStore('productCategory', () => {
  // ==========================================
  // STATE
  // ==========================================
  const categories = ref<ProductCategory[]>([]);
  const allCategories = ref<ProductCategory[]>([]);
  const isLoading = ref<boolean>(false);
  /** In-flight requests; the list and the dropdown often load together. */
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

  const pagination = ref<ProductCategoryPagination>({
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
  };

  /**
   * Split an API failure into the two channels the UI reacts to:
   * 422 -> per-field validation errors, anything else -> general error
   * (a 409 conflict keeps the backend message and the status).
   */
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
  const fetchCategories = async (filters: ProductCategoryFilters = {}): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await catalogCategoryApi.getCategories(filters);

      categories.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch menu categories.');
    } finally {
      endRequest();
    }
  };

  /**
   * Dropdown mode: the whole list without pagination meta.
   */
  const fetchAllCategories = async (
    filters: Omit<ProductCategoryFilters, 'all' | 'page' | 'per_page'> = {},
  ): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await catalogCategoryApi.getCategories({ ...filters, all: 'true' });
      allCategories.value = response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch menu categories.');
    } finally {
      endRequest();
    }
  };

  const fetchCategoryById = async (id: number): Promise<ProductCategory | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await catalogCategoryApi.getCategoryById(id);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch category details.');
      return null;
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // WRITE
  // ==========================================
  const createCategory = async (
    payload: ProductCategoryPayload,
  ): Promise<ProductCategory | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await catalogCategoryApi.createCategory(payload);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to create category.');
      return null;
    } finally {
      endRequest();
    }
  };

  const updateCategory = async (
    id: number,
    payload: ProductCategoryPayload,
  ): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogCategoryApi.updateCategory(id, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to update category.');
      return false;
    } finally {
      endRequest();
    }
  };

  const deleteCategory = async (id: number): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await catalogCategoryApi.deleteCategory(id);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete category.');
      return false;
    } finally {
      endRequest();
    }
  };

  return {
    // State
    categories,
    allCategories,
    isLoading,
    errorMessage,
    errorStatus,
    validationErrors,
    pagination,
    // Actions
    clearErrors,
    fetchCategories,
    fetchAllCategories,
    fetchCategoryById,
    createCategory,
    updateCategory,
    deleteCategory,
  };
});
