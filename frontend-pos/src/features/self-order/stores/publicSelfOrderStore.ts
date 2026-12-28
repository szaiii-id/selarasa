import { defineStore } from 'pinia';
import { ref } from 'vue';
import { publicSelfOrderApi } from '../api/publicSelfOrderApi';
import {
  extractSelfOrderError,
  formatSelfOrderPriceChanged,
  publicSelfOrderErrorMessage,
} from '../utils/selfOrderError';
import type {
  SelfOrderMenu,
  SelfOrderPricing,
  SelfOrderQuotePayload,
  SelfOrderRequest,
  SelfOrderSubmitPayload,
} from '../types/selfOrder';

const STORAGE_PREFIX = 'selarasa.self-order.tracking.';

const trackingStorageKey = (token: string): string => `${STORAGE_PREFIX}${token}`;

export const usePublicSelfOrderStore = defineStore('publicSelfOrder', () => {
  const menu = ref<SelfOrderMenu | null>(null);
  const isLoadingMenu = ref(false);
  const loadError = ref<string | null>(null);
  const loadErrorCode = ref<string | null>(null);

  const quote = ref<SelfOrderPricing | null>(null);
  const isQuoting = ref(false);
  const quoteError = ref<string | null>(null);

  const request = ref<SelfOrderRequest | null>(null);
  const trackingToken = ref<string | null>(null);
  const isSubmitting = ref(false);
  const isCancelling = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);

  const resetError = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
  };

  const loadMenu = async (token: string): Promise<boolean> => {
    isLoadingMenu.value = true;
    loadError.value = null;
    loadErrorCode.value = null;

    try {
      const response = await publicSelfOrderApi.getMenu(token);
      menu.value = response.data.data;
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      loadErrorCode.value = info.code ?? (info.status === 404 ? 'table_qr_not_found' : null);
      loadError.value = publicSelfOrderErrorMessage(info, 'Gagal memuat menu. Coba lagi.');
      menu.value = null;
      return false;
    } finally {
      isLoadingMenu.value = false;
    }
  };

  const loadQuote = async (token: string, payload: SelfOrderQuotePayload): Promise<boolean> => {
    isQuoting.value = true;
    quoteError.value = null;

    try {
      const response = await publicSelfOrderApi.quote(token, payload);
      quote.value = response.data.data.pricing;
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      quote.value = null;
      quoteError.value = publicSelfOrderErrorMessage(info, 'Gagal menghitung total pesanan.');
      return false;
    } finally {
      isQuoting.value = false;
    }
  };

  const trackingStorage = (): Storage | null => {
    if (typeof window === 'undefined') return null;
    try {
      return window.sessionStorage;
    } catch {
      return null;
    }
  };

  const persistTracking = (token: string, nextTracking: string | null): void => {
    const storage = trackingStorage();
    if (!storage) return;

    try {
      if (nextTracking) {
        storage.setItem(trackingStorageKey(token), nextTracking);
      } else {
        storage.removeItem(trackingStorageKey(token));
      }
    } catch {
      // Private browsing or blocked storage: keep the request state in memory only.
    }
  };

  const readTracking = (token: string): string | null => {
    const storage = trackingStorage();
    if (!storage) return null;

    try {
      return storage.getItem(trackingStorageKey(token));
    } catch {
      return null;
    }
  };

  const submit = async (
    token: string,
    payload: SelfOrderSubmitPayload,
    idempotencyKey: string,
  ): Promise<boolean> => {
    isSubmitting.value = true;
    resetError();

    try {
      const response = await publicSelfOrderApi.submit(token, payload, idempotencyKey);
      request.value = response.data.data.request;
      trackingToken.value = response.data.data.tracking_token;
      persistTracking(token, response.data.data.tracking_token);
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      errorCode.value = info.code ?? null;
      if (info.code === 'price_changed') {
        errorMessage.value = formatSelfOrderPriceChanged(info);
      } else {
        errorMessage.value = publicSelfOrderErrorMessage(info, 'Gagal mengirim pesanan. Coba lagi.');
      }
      return false;
    } finally {
      isSubmitting.value = false;
    }
  };

  const refreshRequest = async (token: string, tracking?: string): Promise<boolean> => {
    const activeTracking = tracking ?? trackingToken.value ?? readTracking(token);
    if (!activeTracking) return false;

    try {
      const response = await publicSelfOrderApi.getRequest(token, activeTracking);
      request.value = response.data.data;
      trackingToken.value = activeTracking;
      persistTracking(token, activeTracking);
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      if (info.status === 404) {
        request.value = null;
        trackingToken.value = null;
        persistTracking(token, null);
      }
      return false;
    }
  };

  const cancelRequest = async (token: string): Promise<boolean> => {
    const activeTracking = trackingToken.value ?? readTracking(token);
    if (!activeTracking) return false;

    isCancelling.value = true;
    resetError();

    try {
      const response = await publicSelfOrderApi.cancelRequest(token, activeTracking);
      request.value = response.data.data;
      return true;
    } catch (error: unknown) {
      const info = extractSelfOrderError(error);
      errorCode.value = info.code ?? null;
      errorMessage.value = publicSelfOrderErrorMessage(info, 'Gagal membatalkan pesanan.');
      return false;
    } finally {
      isCancelling.value = false;
    }
  };

  const clearLastRequest = (token: string): void => {
    request.value = null;
    trackingToken.value = null;
    persistTracking(token, null);
  };

  const reset = (): void => {
    menu.value = null;
    isLoadingMenu.value = false;
    loadError.value = null;
    loadErrorCode.value = null;
    quote.value = null;
    isQuoting.value = false;
    quoteError.value = null;
    request.value = null;
    trackingToken.value = null;
    isSubmitting.value = false;
    isCancelling.value = false;
    resetError();
  };

  return {
    menu,
    isLoadingMenu,
    loadError,
    loadErrorCode,
    quote,
    isQuoting,
    quoteError,
    request,
    trackingToken,
    isSubmitting,
    isCancelling,
    errorMessage,
    errorCode,
    resetError,
    loadMenu,
    loadQuote,
    submit,
    refreshRequest,
    cancelRequest,
    readTracking,
    clearLastRequest,
    reset,
  };
});
