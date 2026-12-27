import api from '@/shared/api/axios';
import type {
  CancelPaymentSessionPayload,
  OrderCheckoutRequest,
  OrderHistoryFilters,
  OrderPaymentLegPayload,
  OrderQuoteRequest,
  PosOrder,
} from '@shared/types/order';

/**
 * POS order endpoints.
 * Backend: App\Http\Controllers\Api\V1\Pos\Order\OrderController.
 */
export const orderApi = {
  quote(payload: OrderQuoteRequest) {
    return api.post('/pos/orders/quote', payload);
  },

  checkout(payload: OrderCheckoutRequest, idempotencyKey: string) {
    return api.post('/pos/orders', payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  history(params: OrderHistoryFilters = {}) {
    return api.get('/pos/orders', { params });
  },

  show(orderId: number) {
    return api.get(`/pos/orders/${orderId}`);
  },

  partiallyPaid() {
    return api.get<{ data: PosOrder[]; meta: { total: number } }>('/pos/orders/partially-paid');
  },

  addPayment(orderId: number, payload: OrderPaymentLegPayload, idempotencyKey: string) {
    return api.post<{
      data: {
        order: PosOrder;
        payments: PosOrder['payments'];
        active_payment_intent: PosOrder['active_payment_intent'];
        open_drawer: boolean;
      };
    }>(`/pos/orders/${orderId}/payments`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  cancelPaymentSession(orderId: number, payload: CancelPaymentSessionPayload) {
    return api.post<{ data: PosOrder; voided_payment_ids: number[] }>(
      `/pos/orders/${orderId}/payments/cancel-session`,
      payload,
    );
  },

  refundOrder(orderId: number, payload: Record<string, unknown>, idempotencyKey: string, outletId?: number | null) {
    return api.post(`/backoffice/orders/${orderId}/refunds`, payload, {
      headers: {
        'Idempotency-Key': idempotencyKey,
        ...(outletId ? { 'X-Outlet-Id': String(outletId) } : {}),
      },
    });
  },
};
