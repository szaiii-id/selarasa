import api from '@/shared/api/axios';
import type { PosSelfOrderQueueResponse, SelfOrderRequest } from '../types/selfOrder';

interface ApiEnvelope<T> {
  data: T;
}

export const posSelfOrderApi = {
  getQueue() {
    return api.get<PosSelfOrderQueueResponse>('/pos/self-orders');
  },

  confirm(id: number, idempotencyKey: string) {
    return api.post<
      ApiEnvelope<{ request: SelfOrderRequest; open_bill_id: number; open_bill_round_no: number }>
    >(`/pos/self-orders/${id}/confirm`, {}, { headers: { 'Idempotency-Key': idempotencyKey } });
  },

  reject(id: number, reason: string) {
    return api.post<ApiEnvelope<SelfOrderRequest>>(`/pos/self-orders/${id}/reject`, { reason });
  },
};
