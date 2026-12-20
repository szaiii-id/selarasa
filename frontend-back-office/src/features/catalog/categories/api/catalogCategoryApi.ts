import api from '@/shared/api/axios';
import type {
  ProductCategoryFilters,
  ProductCategoryPayload,
} from '../types/productCategory';

/**
 * Menu catalog category endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Catalog\ProductCategoryController.
 */
export const catalogCategoryApi = {
  /**
   * Paginated list, or the whole filtered list when `all: 'true'`
   * (used by the parent dropdown).
   */
  getCategories(params: ProductCategoryFilters = {}) {
    return api.get('/backoffice/catalog/product-categories', { params });
  },

  getCategoryById(id: number) {
    return api.get(`/backoffice/catalog/product-categories/${id}`);
  },

  createCategory(payload: ProductCategoryPayload) {
    return api.post('/backoffice/catalog/product-categories', payload);
  },

  updateCategory(id: number, payload: ProductCategoryPayload) {
    return api.put(`/backoffice/catalog/product-categories/${id}`, payload);
  },

  deleteCategory(id: number) {
    return api.delete(`/backoffice/catalog/product-categories/${id}`);
  },
};
