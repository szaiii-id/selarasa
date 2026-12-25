import { defineStore } from 'pinia';
import { ref } from 'vue';
import { paymentApi } from '../api/paymentApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  PaymentIntentBackOffice,
  PaymentMdrRate,
  PaymentMdrRatePayload,
  PaymentRefund,
  PaymentSettlementBatch,
} from '@shared/types/payment';

interface ListMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export const usePaymentOpsStore = defineStore('paymentOps', () => {
  const mdrRates = ref<PaymentMdrRate[]>([]);
  const mdrMeta = ref<ListMeta>({ current_page: 1, last_page: 1, per_page: 50, total: 0 });
  const settlements = ref<PaymentSettlementBatch[]>([]);
  const settlementMeta = ref<ListMeta>({ current_page: 1, last_page: 1, per_page: 15, total: 0 });
  const intents = ref<PaymentIntentBackOffice[]>([]);
  const intentMeta = ref<ListMeta>({ current_page: 1, last_page: 1, per_page: 15, total: 0 });
  const selectedIntent = ref<PaymentIntentBackOffice | null>(null);

  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const resetFeedback = (): void => {
    errorMessage.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    validationErrors.value = {};

    if (isApiError(error)) {
      const status = error.response?.status;
      const data = error.response?.data as
        | { message?: string; errors?: Record<string, string[]>; code?: string }
        | undefined;

      if (status === 422 && data?.errors) {
        validationErrors.value = data.errors;
        errorMessage.value = data.message ?? fallback;
        return;
      }

      if (status === 409 && (data?.message ?? '').includes('outlet_inactive')) {
        errorMessage.value = 'Outlet nonaktif. Data pembayaran hanya dapat dibaca.';
        return;
      }

      errorMessage.value = data?.message ?? fallback;
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const loadMdrRates = async (params: Record<string, unknown> = {}): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();

    try {
      const response = await paymentApi.getMdrRates(params);
      mdrRates.value = response.data.data;
      mdrMeta.value = response.data.meta;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat tarif MDR.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const createMdrRate = async (payload: PaymentMdrRatePayload): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();

    try {
      await paymentApi.createMdrRate(payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menyimpan tarif MDR.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const closeMdrRate = async (id: number, effectiveTo: string): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();

    try {
      await paymentApi.closeMdrRate(id, { effective_to: effectiveTo });
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menutup tarif MDR.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const loadSettlements = async (params: Record<string, unknown> = {}): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();

    try {
      const response = await paymentApi.getSettlements(params);
      settlements.value = response.data.data;
      settlementMeta.value = response.data.meta;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat rekonsiliasi settlement.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const importSettlement = async (payload: {
    provider: 'sandbox' | 'midtrans';
    settlement_date: string;
    file: File;
  }): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();

    try {
      await paymentApi.importSettlement(payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal mengimpor CSV settlement.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const loadIntents = async (params: Record<string, unknown> = {}): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();

    try {
      const response = await paymentApi.getIntents(params);
      intents.value = response.data.data;
      intentMeta.value = response.data.meta;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat antrean transaksi pembayaran.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadIntent = async (uuid: string): Promise<boolean> => {
    resetFeedback();

    try {
      selectedIntent.value = (await paymentApi.getIntent(uuid)).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat detail transaksi pembayaran.');
      return false;
    }
  };

  const retrySettle = async (uuid: string): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();

    try {
      const response = await paymentApi.retrySettle(uuid);
      selectedIntent.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal mengulang settlement.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const resolveUnsettled = async (uuid: string, note: string | null): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();

    try {
      const response = await paymentApi.resolveUnsettled(uuid, note);
      selectedIntent.value = response.data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menyelesaikan transaksi unsettled.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const createRefund = async (
    uuid: string,
    payload: { refund_type: 'full' | 'partial'; amount: string; reason: string },
  ): Promise<PaymentRefund | null> => {
    isSaving.value = true;
    resetFeedback();

    try {
      const response = await paymentApi.createRefund(uuid, payload);
      return response.data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal mengajukan refund.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const resolveManualRefund = async (
    uuid: string,
    payload: { manual_reference: string; manual_settled_at: string; manual_note?: string | null },
  ): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();

    try {
      await paymentApi.resolveManualRefund(uuid, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menyelesaikan refund manual.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    mdrRates,
    mdrMeta,
    settlements,
    settlementMeta,
    intents,
    intentMeta,
    selectedIntent,
    isLoading,
    isSaving,
    errorMessage,
    validationErrors,
    resetFeedback,
    loadMdrRates,
    createMdrRate,
    closeMdrRate,
    loadSettlements,
    importSettlement,
    loadIntents,
    loadIntent,
    retrySettle,
    resolveUnsettled,
    createRefund,
    resolveManualRefund,
  };
});
