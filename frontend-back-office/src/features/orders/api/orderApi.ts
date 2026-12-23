import api from '@/shared/api/axios';
import type {
  BackOfficeOrderFilters,
  OrderVoidRequest,
} from '@shared/types/order';

/**
 * Back Office order endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Order\OrderController.
 */
export const orderApi = {
  index(params: BackOfficeOrderFilters = {}) {
    return api.get('/backoffice/orders', { params });
  },

  show(orderId: number) {
    return api.get(`/backoffice/orders/${orderId}`);
  },

  void(orderId: number, payload: OrderVoidRequest, idempotencyKey: string) {
    return api.post(`/backoffice/orders/${orderId}/void`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },
};
