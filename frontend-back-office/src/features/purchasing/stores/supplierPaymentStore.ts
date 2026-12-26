import { defineStore } from 'pinia';
import { ref } from 'vue';
import { purchasingApi } from '../api/purchasingApi';
import { usePurchasingFeedback } from './purchasingFeedback';
import type {
  PaginationMeta,
  PurchasingListFilters,
  SupplierInvoice,
  SupplierPayment,
  SupplierPaymentPayload,
} from '../types/purchasing';

const emptyMeta = (): PaginationMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
});

export const useSupplierPaymentStore = defineStore('supplierPayment', () => {
  const payments = ref<SupplierPayment[]>([]);
  const current = ref<SupplierPayment | null>(null);
  const lastInvoice = ref<SupplierInvoice | null>(null);
  const meta = ref<PaginationMeta>(emptyMeta());
  const isLoading = ref(false);
  const isSaving = ref(false);
  const feedback = usePurchasingFeedback();

  const fetchList = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.listPayments(params);
      payments.value = response.data.data;
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal memuat pembayaran supplier.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const fetchDetail = async (id: number): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.showPayment(id);
      current.value = response.data.data;
      return true;
    } catch (error: unknown) {
      current.value = null;
      feedback.handleError(error, 'Gagal memuat detail pembayaran supplier.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const create = async (
    invoiceId: number,
    payload: SupplierPaymentPayload,
    idempotencyKey: string,
  ): Promise<SupplierPayment | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.createPayment(invoiceId, payload, idempotencyKey);
      current.value = response.data.data;
      lastInvoice.value = response.data.invoice;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal mencatat pembayaran supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const voidPayment = async (
    id: number,
    version: number,
    reason: string,
  ): Promise<SupplierPayment | null> => {
    isSaving.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.voidPayment(id, version, reason);
      current.value = response.data.data;
      lastInvoice.value = response.data.invoice;
      return response.data.data;
    } catch (error: unknown) {
      feedback.handleError(error, 'Gagal membatalkan pembayaran supplier.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    payments,
    current,
    lastInvoice,
    meta,
    isLoading,
    isSaving,
    ...feedback,
    fetchList,
    fetchDetail,
    create,
    voidPayment,
  };
});
