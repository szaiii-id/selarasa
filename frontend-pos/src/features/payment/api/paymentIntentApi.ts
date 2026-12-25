import api from '@/shared/api/axios';
import type { CreatePaymentIntentPayload, PaymentIntent } from '@shared/types/payment';

/**
 * POS dynamic QRIS payment intent endpoints (PRD-SR-PAY-003 §10.1).
 */
export const paymentIntentApi = {
  create(payload: CreatePaymentIntentPayload, idempotencyKey: string) {
    return api.post<{ data: PaymentIntent }>('/pos/payment-intents', payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  show(uuid: string) {
    return api.get<{ data: PaymentIntent }>(`/pos/payment-intents/${uuid}`);
  },

  refresh(uuid: string) {
    return api.post<{ data: PaymentIntent }>(`/pos/payment-intents/${uuid}/refresh`);
  },

  cancel(uuid: string) {
    return api.post<{ data: PaymentIntent }>(`/pos/payment-intents/${uuid}/cancel`);
  },
};
