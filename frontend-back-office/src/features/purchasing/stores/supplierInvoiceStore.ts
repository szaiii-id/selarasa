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
  PurchasingListFilters,
  SupplierInvoice,
  SupplierInvoicePayload,
} from '../types/purchasing';

const emptyMeta = (): PaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
});

export const useSupplierInvoiceStore = defineStore('supplierInvoice', () => {
  const invoices = ref<SupplierInvoice[]>([]);
  const orderOptions = ref<PurchaseOrder[]>([]);
  const current = ref<SupplierInvoice | null>(null);
  const meta = ref<PaginationMeta>(emptyMeta());
  const isLoading = ref(false);
  const isSaving = ref(false);
  const isExporting = ref(false);
  const feedback = usePurchasingFeedback();

  const fetchList = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.listInvoices(params);
      invoices.value = response.data.data;
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat invoice supplier.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchOrderOptions = async (): Promise<boolean> => {
    try {
      const response = await purchasingApi.listPurchaseOrders({ per_page: 100, page: 1 });
      orderOptions.value = response.data.data.filter((order) =>
        (order.items ?? []).some((item) => Number(item.available_to_invoice_qty) > 0),
      );
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat purchase order untuk invoice.');
      return false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.showInvoice(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      current.value = null;
      feedback.handleError(error, 'Gagal memuat detail invoice supplier.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const create = async (payload: SupplierInvoicePayload): Promise<SupplierInvoice | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.createInvoice(payload);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal mencatat invoice supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const voidInvoice = async (
    id: number,
    version: number,
    reason: string,
  ): Promise<SupplierInvoice | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.voidInvoice(id, version, reason);
      current.value = response.data.data;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal membatalkan invoice supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const exportCsv = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isExporting.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.exportInvoices(params);
      const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8' });
      const filename = resolveDownloadFilename(response.headers, 'supplier-invoices.csv');
      triggerBlobDownload(blob, filename);
      return true;
    } catch (error: unknown) {
      feedback.errorMessage.value = await getCsvExportErrorMessage(
        error,
        'Gagal mengekspor invoice supplier.',
      );
      return false;
    } finally {
      isExporting.value = false;
    }
  };

  return {
    invoices,
    orderOptions,
    current,
    meta,
    isLoading,
    isSaving,
    isExporting,
    ...feedback,
    fetchList,
    fetchOrderOptions,
    fetchDetail,
    create,
    voidInvoice,
    exportCsv,
  };
});
