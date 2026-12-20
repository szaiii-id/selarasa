import api from '@/shared/api/axios';
import type {
  CatalogSettingPayload,
  RecipeOverviewFilters,
} from '../types/recipe';

/**
 * Recipe overview and catalogue policy endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Catalog\{RecipeOverviewController,CatalogSettingController}.
 */
export const recipeApi = {
  // ==========================================
  // RECIPE OVERVIEW (HPP and margin per variant)
  // ==========================================
  getOverview(params: RecipeOverviewFilters = {}) {
    return api.get('/backoffice/catalog/recipes', { params });
  },

  // ==========================================
  // CATALOG SETTINGS (food cost target)
  // ==========================================
  /** Admin and manager only; inventory is not offered this endpoint. */
  getCatalogSetting() {
    return api.get('/backoffice/catalog/settings');
  },

  /** Admin only: a dot-decimal string between 0.01 and 100. */
  updateCatalogSetting(payload: CatalogSettingPayload) {
    return api.put('/backoffice/catalog/settings', payload);
  },
};
