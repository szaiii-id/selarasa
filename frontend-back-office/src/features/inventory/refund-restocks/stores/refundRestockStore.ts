import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import { refundRestockApi } from '../api/refundRestockApi';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import type {
  RefundRestockFilters,
  RefundRestockItem,
  RefundRestockStatus,
} from '../types/refundRestock';

export const useRefundRestockStore = defineStore('refundRestock', () => {
  const items = ref<RefundRestockItem[]>([]);
  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const successMessage = ref<string | null>(null);
  const filters = ref<RefundRestockFilters>({ status: '', page: 1, per_page: 15 });
  const meta = ref({ current_page: 1, last_page: 1, per_page: 15, total: 0 });

  const deferredCount = computed(() => items.value.filter((item) => item.status === 'deferred').length);

  const fetchItems = async (overrides: RefundRestockFilters = {}): Promise<boolean> => {
    filters.value = { ...filters.value, ...overrides };
    isLoading.value = true;
    errorMessage.value = null;
    successMessage.value = null;

    try {
      const params: Record<string, string | number> = {};
      if (filters.value.status) params.status = filters.value.status;
      if (filters.value.order_id !== '' && filters.value.order_id !== undefined) params.order_id = Number(filters.value.order_id);
      if (filters.value.page) params.page = Number(filters.value.page);
      if (filters.value.per_page) params.per_page = Number(filters.value.per_page);
      const response = await refundRestockApi.list(params);
      items.value = response.data.data;
      if (response.data.meta) meta.value = response.data.meta;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat antrean refund restock.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const setStatus = async (status: RefundRestockStatus | ''): Promise<void> => {
    await fetchItems({ status, page: 1 });
  };

  const retry = async (id: number): Promise<boolean> => {
    isSaving.value = true;
    errorMessage.value = null;
    successMessage.value = null;
    try {
      await refundRestockApi.retry(id);
      successMessage.value = 'Restock berhasil diposting ulang.';
      await fetchItems();
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal mencoba restock ulang.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const dismiss = async (id: number, resolutionNote: string): Promise<boolean> => {
    isSaving.value = true;
    errorMessage.value = null;
    successMessage.value = null;
    try {
      await refundRestockApi.dismiss(id, resolutionNote);
      successMessage.value = 'Antrean restock dibatalkan.';
      await fetchItems();
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal membatalkan restock.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const clearMessages = (): void => {
    errorMessage.value = null;
    successMessage.value = null;
  };

  return {
    items,
    isLoading,
    isSaving,
    errorMessage,
    successMessage,
    filters,
    meta,
    deferredCount,
    fetchItems,
    setStatus,
    retry,
    dismiss,
    clearMessages,
  };
});
