import api from '@/shared/api/axios';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type {
  CreatePaymentLinkPayload,
  PaymentChannelCatalogResponse,
  PaymentLink,
  PaymentLinkListResponse,
  RemotePaymentMethod,
} from '@shared/types/payment';

export const paymentLinkApi = {
  getChannels() {
    return api.get<PaymentChannelCatalogResponse>('/backoffice/payment-links/channels');
  },

  getLinks(params: Record<string, unknown> = {}) {
    return api.get<PaymentLinkListResponse>('/backoffice/payment-links', { params });
  },

  getLink(id: number) {
    return api.get<{ data: PaymentLink }>(`/backoffice/payment-links/${id}`);
  },

  createLink(payload: CreatePaymentLinkPayload, idempotencyKey = newIdempotencyKey()) {
    return api.post<{ data: PaymentLink }>('/backoffice/payment-links', payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  cancelLink(id: number, reason?: string | null) {
    return api.post<{ data: PaymentLink }>(`/backoffice/payment-links/${id}/cancel`, {
      reason: reason ?? null,
    });
  },

  reissueLink(
    id: number,
    payload: { allowed_channels?: RemotePaymentMethod[]; ttl_minutes?: number; customer_label?: string | null } = {},
  ) {
    return api.post<{ data: PaymentLink }>(`/backoffice/payment-links/${id}/reissue`, payload);
  },

  getFormProducts() {
    return api.get('/backoffice/catalog/products', { params: { per_page: 100 } });
  },

  getFormSalesChannels() {
    return api.get('/backoffice/catalog/sales-channels', { params: { per_page: 100 } });
  },

  retryStock(orderId: number) {
    return api.post(`/backoffice/orders/${orderId}/retry-stock`);
  },

  releaseKds(orderId: number) {
    return api.post(`/backoffice/orders/${orderId}/release-kds`);
  },
};
