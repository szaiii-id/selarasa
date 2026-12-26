import api from '@/shared/api/axios';
import type {
  ModifierGroupFilters,
  ModifierGroupPayload,
  ModifierGroupUpdatePayload,
  ModifierOptionPayload,
  ModifierOptionUpdatePayload,
  ModifierRulePayload,
  ModifierSimulationPayload,
  OutletModifierSettingPayload,
  ProductModifierAttachmentPayload,
} from '../types/modifier';

/**
 * Modifier catalogue, product attachment and simulation endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Catalog\{
 *   ModifierGroupController, ModifierOptionController, ModifierRuleController,
 *   ProductModifierGroupController, ModifierSimulationController}.
 */
export const modifierApi = {
  // ==========================================
  // GROUPS
  // ==========================================
  getGroups(params: ModifierGroupFilters = {}) {
    return api.get('/backoffice/catalog/modifier-groups', { params });
  },

  getGroup(id: number) {
    return api.get(`/backoffice/catalog/modifier-groups/${id}`);
  },

  createGroup(payload: ModifierGroupPayload) {
    return api.post('/backoffice/catalog/modifier-groups', payload);
  },

  /** `expected_version` is the optimistic lock (409 when stale). */
  updateGroup(id: number, payload: ModifierGroupUpdatePayload) {
    return api.put(`/backoffice/catalog/modifier-groups/${id}`, payload);
  },

  deleteGroup(id: number) {
    return api.delete(`/backoffice/catalog/modifier-groups/${id}`);
  },

  // ==========================================
  // OPTIONS
  // ==========================================
  createOption(groupId: number, payload: ModifierOptionPayload) {
    return api.post(`/backoffice/catalog/modifier-groups/${groupId}/options`, payload);
  },

  /** `expected_version` is the option version (409 when stale). */
  updateOption(optionId: number, payload: ModifierOptionUpdatePayload) {
    return api.put(`/backoffice/catalog/modifier-options/${optionId}`, payload);
  },

  deleteOption(optionId: number) {
    return api.delete(`/backoffice/catalog/modifier-options/${optionId}`);
  },

  updateOutletSetting(optionId: number, payload: OutletModifierSettingPayload) {
    return api.put(`/backoffice/catalog/modifier-options/${optionId}/outlet-settings`, payload);
  },

  // ==========================================
  // RULES
  // ==========================================
  getRules(optionId: number) {
    return api.get(`/backoffice/catalog/modifier-options/${optionId}/rules`);
  },

  /** Replace-all; `expected_version` is the option version (409 when stale). */
  updateRules(optionId: number, expectedVersion: number, rules: ModifierRulePayload[]) {
    return api.put(`/backoffice/catalog/modifier-options/${optionId}/rules`, {
      expected_version: expectedVersion,
      rules,
    });
  },

  // ==========================================
  // PRODUCT ATTACHMENTS
  // ==========================================
  getProductAttachments(productId: number) {
    return api.get(`/backoffice/catalog/products/${productId}/modifier-groups`);
  },

  updateProductAttachments(productId: number, groups: ProductModifierAttachmentPayload[]) {
    return api.put(`/backoffice/catalog/products/${productId}/modifier-groups`, { groups });
  },

  // ==========================================
  // SIMULATION
  // ==========================================
  simulate(payload: ModifierSimulationPayload) {
    return api.post('/backoffice/catalog/modifier-simulations', payload);
  },

  // ==========================================
  // LOOKUPS (inventory/catalog masters)
  // ==========================================
  getMaterials(params: Record<string, unknown> = {}, config: { signal?: AbortSignal } = {}) {
    return api.get('/backoffice/inventory/materials', { params, ...config });
  },

  getUnits(params: Record<string, unknown> = {}) {
    return api.get('/backoffice/inventory/units', { params });
  },

  getProducts(params: Record<string, unknown> = {}) {
    return api.get('/backoffice/catalog/products', { params });
  },
};
