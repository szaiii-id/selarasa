import api from '@/shared/api/axios';
import type {
  CatalogSettingPayload,
  RecipeClearPayload,
  RecipeCopyPayload,
  RecipeOverviewFilters,
  RecipePreviewPayload,
  RecipeSavePayload,
} from '../types/recipe';

/**
 * Recipe overview, builder and catalogue policy endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Catalog\{RecipeOverviewController,VariantRecipeController,CatalogSettingController}.
 */
export const recipeApi = {
  // ==========================================
  // RECIPE OVERVIEW (HPP and margin per variant)
  // ==========================================
  getOverview(params: RecipeOverviewFilters = {}) {
    return api.get('/backoffice/catalog/recipes', { params });
  },

  // ==========================================
  // VARIANT RECIPE BUILDER (BOM)
  // ==========================================
  /**
   * Detail of one variant's recipe with the active outlet's HPP summary.
   * Inventory receives the same composition without any cost field.
   */
  getVariantRecipe(variantId: number) {
    return api.get(`/backoffice/catalog/variants/${variantId}/recipe`);
  },

  /** Compute a draft's HPP without saving it. */
  previewVariantRecipe(variantId: number, payload: RecipePreviewPayload) {
    return api.post(`/backoffice/catalog/variants/${variantId}/recipe/preview`, payload);
  },

  /** Replace the recipe; `expected_version` is the optimistic lock (409 on mismatch). */
  saveVariantRecipe(variantId: number, payload: RecipeSavePayload) {
    return api.put(`/backoffice/catalog/variants/${variantId}/recipe`, payload);
  },

  /** Explicitly empty the recipe with a mandatory reason. */
  clearVariantRecipe(variantId: number, payload: RecipeClearPayload) {
    // Axios carries a DELETE body in the request config, not as a second argument.
    return api.delete(`/backoffice/catalog/variants/${variantId}/recipe`, { data: payload });
  },

  /** Copy another variant's recipe onto this one. */
  copyVariantRecipe(variantId: number, payload: RecipeCopyPayload) {
    return api.post(`/backoffice/catalog/variants/${variantId}/recipe/copy`, payload);
  },

  // ==========================================
  // RECIPE REVISION HISTORY (append-only log)
  // ==========================================
  /** Paginated history, newest first. Readable by admin, manager and inventory. */
  getVariantRevisions(variantId: number, params: { page?: number; per_page?: number } = {}) {
    return api.get(`/backoffice/catalog/variants/${variantId}/recipe/revisions`, { params });
  },

  /** One revision with its rupiah-free snapshot and the diff to the previous version. */
  getVariantRevision(variantId: number, revisionId: number) {
    return api.get(
      `/backoffice/catalog/variants/${variantId}/recipe/revisions/${revisionId}`,
    );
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
