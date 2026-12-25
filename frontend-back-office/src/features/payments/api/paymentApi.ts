import api from '@/shared/api/axios';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type {
  PaymentIntentBackOffice,
  PaymentIntentBackOfficeListResponse,
  PaymentMdrRate,
  PaymentMdrRateListResponse,
  PaymentMdrRatePayload,
  PaymentRefund,
  PaymentSettlementBatch,
  PaymentSettlementListResponse,
} from '@shared/types/payment';

export const paymentApi = {
  getMdrRates(params: Record<string, unknown> = {}) {
    return api.get<PaymentMdrRateListResponse>('/backoffice/payments/mdr-rates', { params });
  },

  createMdrRate(payload: PaymentMdrRatePayload) {
    return api.post<{ data: PaymentMdrRate }>('/backoffice/payments/mdr-rates', payload);
  },

  updateMdrRate(id: number, payload: { effective_to: string }) {
    return api.put<{ data: PaymentMdrRate }>(`/backoffice/payments/mdr-rates/${id}`, payload);
  },

  closeMdrRate(id: number, payload: { effective_to: string }) {
    return api.post<{ data: PaymentMdrRate }>(`/backoffice/payments/mdr-rates/${id}/close`, payload);
  },

  getSettlements(params: Record<string, unknown> = {}) {
    return api.get<PaymentSettlementListResponse>('/backoffice/payments/settlements', { params });
  },

  importSettlement(payload: {
    provider: 'sandbox' | 'midtrans';
    settlement_date: string;
    file: File;
  }) {
    const form = new FormData();
    form.append('provider', payload.provider);
    form.append('settlement_date', payload.settlement_date);
    form.append('file', payload.file);

    return api.post<{ data: PaymentSettlementBatch }>('/backoffice/payments/settlements', form, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
  },

  getIntents(params: Record<string, unknown> = {}) {
    return api.get<PaymentIntentBackOfficeListResponse>('/backoffice/payments/intents', { params });
  },

  getIntent(uuid: string) {
    return api.get<{ data: PaymentIntentBackOffice }>(`/backoffice/payments/intents/${uuid}`);
  },

  retrySettle(uuid: string) {
    return api.post<{ data: PaymentIntentBackOffice }>(`/backoffice/payments/intents/${uuid}/retry-settle`);
  },

  resolveUnsettled(uuid: string, resolutionNote: string | null) {
    return api.post<{ data: PaymentIntentBackOffice }>(
      `/backoffice/payments/intents/${uuid}/resolve-unsettled`,
      { resolution_note: resolutionNote },
    );
  },

  createRefund(
    uuid: string,
    payload: {
      refund_type: 'full' | 'partial';
      amount: string;
      reason: string;
    },
    idempotencyKey = newIdempotencyKey(),
  ) {
    return api.post<{ data: PaymentRefund }>(`/backoffice/payments/intents/${uuid}/refunds`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  resolveManualRefund(
    uuid: string,
    payload: {
      manual_reference: string;
      manual_settled_at: string;
      manual_note?: string | null;
    },
  ) {
    return api.post<{ data: PaymentRefund }>(`/backoffice/payments/refunds/${uuid}/resolve-manual`, payload);
  },
};
