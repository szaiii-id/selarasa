import api from '@/shared/api/axios';
import type {
  OrderCheckoutRequest,
  OrderHistoryFilters,
  OrderQuoteRequest,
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
};
