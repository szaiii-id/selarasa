import { defineStore } from 'pinia';
import { ref } from 'vue';
import { purchasingApi } from '../api/purchasingApi';
import { usePurchasingFeedback } from './purchasingFeedback';
import type {
  PaginationMeta,
  PurchasingListFilters,
  Supplier,
  SupplierItemPayload,
  SupplierPayload,
} from '../types/purchasing';

const emptyMeta = (): PaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 50,
  total: 0,
});

export const useSupplierStore = defineStore('supplier', () => {
  const suppliers = ref<Supplier[]>([]);
  const current = ref<Supplier | null>(null);
  const meta = ref<PaginationMeta>(emptyMeta());
  const isLoading = ref(false);
  const isSaving = ref(false);
  const feedback = usePurchasingFeedback();

  const fetchList = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.listSuppliers(params);
      suppliers.value = response.data.data;
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat daftar supplier.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.showSupplier(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      current.value = null;
      feedback.handleError(error, 'Gagal memuat detail supplier.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const create = async (payload: SupplierPayload): Promise<Supplier | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.createSupplier(payload);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal menyimpan supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const update = async (id: number, payload: SupplierPayload): Promise<Supplier | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.updateSupplier(id, payload);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memperbarui supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const deactivate = async (id: number, version?: number): Promise<boolean> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.deactivateSupplier(id, version);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal menonaktifkan supplier.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const replaceItems = async (
    id: number,
    items: SupplierItemPayload[],
  ): Promise<Supplier | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.replaceSupplierItems(id, items);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal menyimpan item supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    suppliers,
    current,
    meta,
    isLoading,
    isSaving,
    ...feedback,
    fetchList,
    fetchDetail,
    create,
    update,
    deactivate,
    replaceItems,
  };
});
