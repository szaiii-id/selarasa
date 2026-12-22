import api from '@/shared/api/axios';
import type { PosCatalogFilters } from '@shared/types/posCatalog';

/**
 * POS catalog endpoints.
 * Backend: App\Http\Controllers\Api\V1\Pos\Catalog\PosCatalogController.
 */
export const catalogApi = {
  getChannels() {
    return api.get('/pos/catalog/channels');
  },

  getCategories(params: { channel_id?: number } = {}) {
    return api.get('/pos/catalog/categories', { params });
  },

  getProducts(filters: PosCatalogFilters = {}) {
    return api.get('/pos/catalog', { params: filters });
  },
};
