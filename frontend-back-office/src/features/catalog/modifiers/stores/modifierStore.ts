import { defineStore } from 'pinia';
import { ref } from 'vue';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  ModifierAffectedProduct,
  ModifierGroup,
  ModifierGroupFilters,
  ModifierGroupPayload,
  ModifierGroupUpdatePayload,
  ModifierOption,
  ModifierOptionPayload,
  ModifierOptionUpdatePayload,
  ModifierPagination,
  ModifierRulePayload,
  ModifierRulesResponse,
  OutletModifierSetting,
  OutletModifierSettingPayload,
  ProductModifierAttachment,
  ProductModifierAttachmentPayload,
} from '../types/modifier';

const CONFLICT_FALLBACK =
  'This modifier data is still in use. Check the attached products and active rules first.';

/**
 * Modifier catalogue state: groups, options, rules, outlet settings and
 * product attachments. Errors are split into field errors (422) and a general
 * message (409 / network), like the other catalog stores.
 */
export const useModifierStore = defineStore('modifier', () => {
  // ==========================================
  // STATE
  // ==========================================
  const groups = ref<ModifierGroup[]>([]);
  const allGroups = ref<ModifierGroup[]>([]);
  const products = ref<{ id: number; name: string; sku: string; stock_mode: string }[]>([]);
  const currentGroup = ref<ModifierGroup | null>(null);
  const rules = ref<ModifierRulesResponse | null>(null);
  const productAttachments = ref<ProductModifierAttachment[]>([]);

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
  const affectedProducts = ref<ModifierAffectedProduct[]>([]);
  const validationErrors = ref<Record<string, string[]>>({});

  const pagination = ref<ModifierPagination>({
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
    affectedProducts.value = [];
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
      status === 409 ? getErrorMessage(error, CONFLICT_FALLBACK) : getErrorMessage(error, fallback);

    if (status === 409 && isApiError(error)) {
      affectedProducts.value =
        (error.response?.data as { errors?: { affected_products?: ModifierAffectedProduct[] } })
          ?.errors?.affected_products ?? [];
    }
  };

  // ==========================================
  // GROUPS
  // ==========================================
  const fetchGroups = async (filters: ModifierGroupFilters = {}): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getGroups(filters);
      groups.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch modifier groups.');
    } finally {
      endRequest();
    }
  };

  const fetchAllGroups = async (): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getGroups({ all: 'true' });
      allGroups.value = response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch modifier groups.');
    } finally {
      endRequest();
    }
  };

  const fetchProducts = async (search = ''): Promise<void> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getProducts({
        search: search || undefined,
        per_page: 100,
      });
      products.value = (response.data.data as {
        id: number;
        name: string;
        sku: string;
        stock_mode: string;
      }[]).map(({ id, name, sku, stock_mode }) => ({ id, name, sku, stock_mode }));
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch products.');
    } finally {
      endRequest();
    }
  };

  const fetchGroup = async (id: number): Promise<ModifierGroup | null> => {    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getGroup(id);
      currentGroup.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch modifier group details.');
      return null;
    } finally {
      endRequest();
    }
  };

  const fetchGroupDetail = async (id: number): Promise<ModifierGroup | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getGroup(id);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch modifier group details.');
      return null;
    } finally {
      endRequest();
    }
  };

  const createGroup = async (payload: ModifierGroupPayload): Promise<ModifierGroup | null> => {    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.createGroup(payload);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to create modifier group.');
      return null;
    } finally {
      endRequest();
    }
  };

  const updateGroup = async (
    id: number,
    payload: ModifierGroupUpdatePayload,
  ): Promise<ModifierGroup | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.updateGroup(id, payload);
      currentGroup.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to update modifier group.');
      return null;
    } finally {
      endRequest();
    }
  };

  const deleteGroup = async (id: number): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await modifierApi.deleteGroup(id);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete modifier group.');
      return false;
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // OPTIONS
  // ==========================================
  const createOption = async (
    groupId: number,
    payload: ModifierOptionPayload,
  ): Promise<ModifierOption | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.createOption(groupId, payload);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to create modifier option.');
      return null;
    } finally {
      endRequest();
    }
  };

  const updateOption = async (
    optionId: number,
    payload: ModifierOptionUpdatePayload,
  ): Promise<ModifierOption | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.updateOption(optionId, payload);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to update modifier option.');
      return null;
    } finally {
      endRequest();
    }
  };

  const deleteOption = async (optionId: number): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      await modifierApi.deleteOption(optionId);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to delete modifier option.');
      return false;
    } finally {
      endRequest();
    }
  };

  const updateOutletSetting = async (
    optionId: number,
    payload: OutletModifierSettingPayload,
  ): Promise<OutletModifierSetting | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.updateOutletSetting(optionId, payload);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to update the outlet setting.');
      return null;
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // RULES
  // ==========================================
  const fetchRules = async (optionId: number): Promise<ModifierRulesResponse | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getRules(optionId);
      rules.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch modifier rules.');
      return null;
    } finally {
      endRequest();
    }
  };

  const saveRules = async (
    optionId: number,
    expectedVersion: number,
    payload: ModifierRulePayload[],
  ): Promise<ModifierRulesResponse | null> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.updateRules(optionId, expectedVersion, payload);
      rules.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to save modifier rules.');
      return null;
    } finally {
      endRequest();
    }
  };

  // ==========================================
  // PRODUCT ATTACHMENTS
  // ==========================================
  const fetchProductAttachments = async (
    productId: number,
  ): Promise<ProductModifierAttachment[]> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.getProductAttachments(productId);
      productAttachments.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Failed to fetch product modifier groups.');
      return [];
    } finally {
      endRequest();
    }
  };

  const saveProductAttachments = async (
    productId: number,
    payload: ProductModifierAttachmentPayload[],
  ): Promise<boolean> => {
    beginRequest();
    clearErrors();

    try {
      const response = await modifierApi.updateProductAttachments(productId, payload);
      productAttachments.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Failed to save product modifier groups.');
      return false;
    } finally {
      endRequest();
    }
  };

  return {
    // State
    groups,
    allGroups,
    products,
    currentGroup,
    rules,
    productAttachments,
    isLoading,
    errorMessage,
    errorStatus,
    affectedProducts,
    validationErrors,
    pagination,
    // Actions
    clearErrors,
    fetchGroups,
    fetchAllGroups,
    fetchProducts,
    fetchGroup,
    fetchGroupDetail,
    createGroup,
    updateGroup,
    deleteGroup,
    createOption,
    updateOption,
    deleteOption,
    updateOutletSetting,
    fetchRules,
    saveRules,
    fetchProductAttachments,
    saveProductAttachments,
  };
});
