import { defineStore } from 'pinia';
import { ref } from 'vue';
import {
  getCsvExportErrorMessage,
  resolveDownloadFilename,
  triggerBlobDownload,
} from '@/features/reports/utils/csvDownload';
import { purchasingApi } from '../api/purchasingApi';
import { usePurchasingFeedback } from './purchasingFeedback';
import type {
  PaginationMeta,
  PurchaseOrder,
  PurchaseOrderPayload,
  PurchasingListFilters,
} from '../types/purchasing';

const emptyMeta = (): PaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
});

export const usePurchaseOrderStore = defineStore('purchaseOrder', () => {
  const orders = ref<PurchaseOrder[]>([]);
  const current = ref<PurchaseOrder | null>(null);
  const meta = ref<PaginationMeta>(emptyMeta());
  const isLoading = ref(false);
  const isSaving = ref(false);
  const isExporting = ref(false);
  const feedback = usePurchasingFeedback();

  const fetchList = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.listPurchaseOrders(params);
      orders.value = response.data.data;
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat purchase order.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.showPurchaseOrder(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      current.value = null;
      feedback.handleError(error, 'Gagal memuat detail purchase order.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const runMutation = async (
    request: () => Promise<{ data: { data: PurchaseOrder } }>,
    fallback: string,
  ): Promise<PurchaseOrder | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await request();
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, fallback);
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const create = (payload: PurchaseOrderPayload): Promise<PurchaseOrder | null> =>
    runMutation(() => purchasingApi.createPurchaseOrder(payload), 'Gagal membuat draft purchase order.');

  const update = (id: number, payload: PurchaseOrderPayload): Promise<PurchaseOrder | null> =>
    runMutation(
      () => purchasingApi.updatePurchaseOrder(id, payload),
      'Gagal memperbarui purchase order.',
    );

  const issue = (id: number, version: number): Promise<PurchaseOrder | null> =>
    runMutation(
      () => purchasingApi.issuePurchaseOrder(id, version),
      'Gagal menerbitkan purchase order.',
    );

  const cancel = (id: number, version: number, reason: string): Promise<PurchaseOrder | null> =>
    runMutation(
      () => purchasingApi.cancelPurchaseOrder(id, version, reason),
      'Gagal membatalkan purchase order.',
    );

  const shortClose = (id: number, version: number, reason: string): Promise<PurchaseOrder | null> =>
    runMutation(
      () => purchasingApi.shortClosePurchaseOrder(id, version, reason),
      'Gagal menutup purchase order.',
    );

  const exportCsv = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isExporting.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.exportPurchaseOrders(params);
      const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8' });
      const filename = resolveDownloadFilename(response.headers, 'purchase-orders.csv');
      triggerBlobDownload(blob, filename);
      return true;
    } catch (error: unknown) {
      feedback.errorMessage.value = await getCsvExportErrorMessage(
        error,
        'Gagal mengekspor purchase order.',
      );
      return false;
    } finally {
      isExporting.value = false;
    }
  };

  return {
    orders,
    current,
    meta,
    isLoading,
    isSaving,
    isExporting,
    ...feedback,
    fetchList,
    fetchDetail,
    create,
    update,
    issue,
    cancel,
    shortClose,
    exportCsv,
  };
});
