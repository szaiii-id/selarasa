import api from '@/shared/api/axios';
import type {
  PaymentMdrRate,
  PaymentMdrRateListResponse,
  PaymentMdrRatePayload,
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
};
