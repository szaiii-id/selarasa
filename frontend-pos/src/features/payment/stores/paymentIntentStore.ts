import { defineStore } from 'pinia';
import { ref } from 'vue';
import { paymentIntentApi } from '@/features/payment/api/paymentIntentApi';
import { toOrderError } from '@shared/utils/orderError';
import type {
  CreatePaymentIntentPayload,
  PaymentIntent,
} from '@shared/types/payment';
import type { OrderError } from '@shared/types/order';

/**
 * Dynamic QRIS intent state for the POS checkout drawer.
 *
 * A pending intent intentionally survives closing/reopening the drawer so the
 * cashier can still check or cancel it; terminal states reset before the next
 * sale.
 */
export const usePaymentIntentStore = defineStore('paymentIntent', () => {
  const intent = ref<PaymentIntent | null>(null);
  const isSubmitting = ref(false);
  const isChecking = ref(false);
  const error = ref<OrderError | null>(null);

  const clearError = (): void => {
    error.value = null;
  };

  const reset = (): void => {
    intent.value = null;
    error.value = null;
    isSubmitting.value = false;
    isChecking.value = false;
  };

  const createIntent = async (
    payload: CreatePaymentIntentPayload,
    idempotencyKey: string,
  ): Promise<PaymentIntent | null> => {
    isSubmitting.value = true;
    error.value = null;

    try {
      const response = await paymentIntentApi.create(payload, idempotencyKey);
      intent.value = response.data.data;
      return intent.value;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    } finally {
      isSubmitting.value = false;
    }
  };

  const loadIntent = async (uuid: string): Promise<PaymentIntent | null> => {
    error.value = null;

    try {
      const response = await paymentIntentApi.show(uuid);
      intent.value = response.data.data;
      return intent.value;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    }
  };

  const refreshIntent = async (uuid: string): Promise<PaymentIntent | null> => {
    isChecking.value = true;
    error.value = null;

    try {
      const response = await paymentIntentApi.refresh(uuid);
      intent.value = response.data.data;
      return intent.value;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    } finally {
      isChecking.value = false;
    }
  };

  const cancelIntent = async (uuid: string): Promise<PaymentIntent | null> => {
    isChecking.value = true;
    error.value = null;

    try {
      const response = await paymentIntentApi.cancel(uuid);
      intent.value = response.data.data;
      return intent.value;
    } catch (caught: unknown) {
      error.value = toOrderError(caught);
      return null;
    } finally {
      isChecking.value = false;
    }
  };

  return {
    intent,
    isSubmitting,
    isChecking,
    error,
    clearError,
    reset,
    createIntent,
    loadIntent,
    refreshIntent,
    cancelIntent,
  };
});
