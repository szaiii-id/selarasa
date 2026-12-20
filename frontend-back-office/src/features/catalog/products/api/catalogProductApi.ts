import api from '@/shared/api/axios';
import type {
  OutletSettingsPayload,
  ProductFilters,
  ProductPayload,
  VariantPayload,
} from '../types/product';

/**
 * Menu catalog product, variant and image endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Catalog\{ProductController,ProductVariantController}.
 */
export const catalogProductApi = {
  // ==========================================
  // PRODUCTS
  // ==========================================
  getProducts(params: ProductFilters = {}) {
    return api.get('/backoffice/catalog/products', { params });
  },

  getProductById(id: number) {
    return api.get(`/backoffice/catalog/products/${id}`);
  },

  createProduct(payload: ProductPayload) {
    return api.post('/backoffice/catalog/products', payload);
  },

  updateProduct(id: number, payload: Partial<ProductPayload>) {
    return api.put(`/backoffice/catalog/products/${id}`, payload);
  },

  deleteProduct(id: number) {
    return api.delete(`/backoffice/catalog/products/${id}`);
  },

  /**
   * Multipart upload. The browser sets the boundary, so no Content-Type is
   * passed here on purpose.
   */
  uploadProductImage(id: number, file: File) {
    const form = new FormData();
    form.append('image', file);
    return api.post(`/backoffice/catalog/products/${id}/image`, form);
  },

  deleteProductImage(id: number) {
    return api.delete(`/backoffice/catalog/products/${id}/image`);
  },

  // ==========================================
  // VARIANTS
  // ==========================================
  getVariants(productId: number) {
    return api.get(`/backoffice/catalog/products/${productId}/variants`);
  },

  createVariant(productId: number, payload: VariantPayload) {
    return api.post(`/backoffice/catalog/products/${productId}/variants`, payload);
  },

  updateVariant(productId: number, variantId: number, payload: Partial<VariantPayload>) {
    return api.put(
      `/backoffice/catalog/products/${productId}/variants/${variantId}`,
      payload,
    );
  },

  deleteVariant(productId: number, variantId: number) {
    return api.delete(`/backoffice/catalog/products/${productId}/variants/${variantId}`);
  },

  // ==========================================
  // OUTLET SETTINGS (current outlet only)
  // ==========================================
  updateOutletSettings(variantId: number, payload: OutletSettingsPayload) {
    return api.put(`/backoffice/catalog/variants/${variantId}/outlet-settings`, payload);
  },
};
