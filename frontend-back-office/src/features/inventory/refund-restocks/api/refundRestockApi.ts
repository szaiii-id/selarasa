import api from '@/shared/api/axios';
import type { RefundRestockFilters, RefundRestockItem } from '../types/refundRestock';

export const refundRestockApi = {
  list(params: RefundRestockFilters = {}) {
    return api.get<{
      data: RefundRestockItem[];
      meta: { current_page: number; last_page: number; per_page: number; total: number };
    }>('/backoffice/inventory/refund-restocks', { params });
  },
  retry(id: number) {
    return api.post<{ data: RefundRestockItem }>(`/backoffice/inventory/refund-restocks/${id}/retry`);
  },
  dismiss(id: number, resolutionNote: string) {
    return api.post<{ data: RefundRestockItem }>(`/backoffice/inventory/refund-restocks/${id}/dismiss`, {
      resolution_note: resolutionNote,
    });
  },
};
