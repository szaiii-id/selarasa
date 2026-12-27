import { defineStore } from 'pinia';
import { ref } from 'vue';
import { publicPayApi } from '../api/publicPayApi';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type {
  PaymentIntentStatus,
  PublicPaymentIntent,
  PublicPaymentLink,
  RemotePaymentMethod,
} from '@shared/types/payment';

const ERROR_MESSAGES: Record<string, string> = {
  payment_link_not_found: 'Link pembayaran tidak ditemukan.',
  link_not_active: 'Link pembayaran sudah tidak aktif.',
  channel_disabled: 'Metode pembayaran ini sedang tidak tersedia.',
  invalid_channel: 'Metode pembayaran tidak valid untuk link ini.',
  active_intent_exists: 'Masih ada pembayaran yang menunggu. Selesaikan atau batalkan dulu.',
  invalid_gateway_url: 'Halaman pembayaran dari penyedia tidak valid.',
  order_not_remote: 'Pesanan tidak lagi menunggu pembayaran.',
  idempotency_conflict: 'Permintaan sebelumnya berbeda. Muat ulang halaman lalu coba lagi.',
};

export const isTerminalIntentStatus = (status: PaymentIntentStatus): boolean =>
  ['settled', 'failed', 'expired', 'cancelled'].includes(status);

export const usePublicPayStore = defineStore('publicPay', () => {
  const link = ref<PublicPaymentLink | null>(null);
  const activeIntent = ref<PublicPaymentIntent | null>(null);
  const isLoading = ref(false);
  const isSubmitting = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const clearError = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
  };

  const extractError = (error: unknown, fallback: string): void => {
    validationErrors.value = {};
    errorCode.value = null;

    if (typeof error === 'object' && error !== null && 'response' in error) {
      const response = (error as {
        response?: {
          status?: number;
          data?: { message?: string; code?: string; errors?: Record<string, string[]> };
        };
      }).response;
      const data = response?.data;
      errorCode.value = data?.code ?? null;

      if (response?.status === 422 && data?.errors) {
        validationErrors.value = data.errors;
      }

      const codeMessage = data?.code ? ERROR_MESSAGES[data.code] : undefined;
      errorMessage.value = codeMessage ?? data?.message ?? fallback;
      return;
    }

    if (error instanceof Error && error.message) {
      errorMessage.value = error.message;
      return;
    }

    errorMessage.value = fallback;
  };

  const syncFromLink = (next: PublicPaymentLink): void => {
    link.value = next;
    activeIntent.value = next.active_intent;
  };

  const loadLink = async (token: string): Promise<boolean> => {
    isLoading.value = true;
    clearError();

    try {
      const response = await publicPayApi.getLink(token);
      syncFromLink(response.data.data);
      return true;
    } catch (error: unknown) {
      extractError(error, 'Gagal memuat link pembayaran.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const startChannel = async (
    token: string,
    channel: RemotePaymentMethod,
    provider: string | null,
    idempotencyKey = newIdempotencyKey(),
  ): Promise<boolean> => {
    isSubmitting.value = true;
    clearError();

    try {
      const response = await publicPayApi.initiateIntent(
        token,
        { channel, provider },
        idempotencyKey,
      );
      activeIntent.value = response.data.data;
      return true;
    } catch (error: unknown) {
      extractError(error, 'Gagal membuat sesi pembayaran.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const refreshActiveIntent = async (token: string): Promise<boolean> => {
    if (activeIntent.value === null) return false;
    clearError();

    try {
      const response = await publicPayApi.refreshIntent(token, activeIntent.value.uuid);
      activeIntent.value = response.data.data;

      if (['settled', 'captured'].includes(response.data.data.status)) {
        await loadLink(token);
      }

      return true;
    } catch (error: unknown) {
      extractError(error, 'Gagal memeriksa status pembayaran.');
      return false;
    }
  };

  const cancelActiveIntent = async (token: string): Promise<boolean> => {
    if (activeIntent.value === null) return false;
    isSubmitting.value = true;
    clearError();

    try {
      const response = await publicPayApi.cancelIntent(token, activeIntent.value.uuid);
      activeIntent.value = response.data.data;
      return true;
    } catch (error: unknown) {
      extractError(error, 'Gagal membatalkan sesi pembayaran.');
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const clearActiveIntent = async (token: string): Promise<void> => {
    activeIntent.value = null;
    await loadLink(token);
  };

  const reset = (): void => {
    link.value = null;
    activeIntent.value = null;
    isLoading.value = false;
    isSubmitting.value = false;
    clearError();
  };

  return {
    link,
    activeIntent,
    isLoading,
    isSubmitting,
    errorMessage,
    errorCode,
    validationErrors,
    loadLink,
    startChannel,
    refreshActiveIntent,
    cancelActiveIntent,
    clearActiveIntent,
    reset,
  };
});
