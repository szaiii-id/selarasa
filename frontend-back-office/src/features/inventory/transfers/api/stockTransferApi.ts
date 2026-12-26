import api from '@/shared/api/axios';
import type {
  StockTransferCreatePayload,
  StockTransferListFilters,
  StockTransferListResponse,
  StockTransferReceivePayload,
  StockTransferResponse,
} from '../types/transfer';

const BASE = '/backoffice/inventory/transfers';

export const stockTransferApi = {
  list(params: StockTransferListFilters = {}) {
    return api.get<StockTransferListResponse>(BASE, { params });
  },

  show(id: number) {
    return api.get<StockTransferResponse>(`${BASE}/${id}`);
  },

  create(payload: StockTransferCreatePayload) {
    return api.post<StockTransferResponse>(BASE, payload);
  },

  dispatch(id: number, version: number, idempotencyKey: string) {
    return api.post<StockTransferResponse>(
      `${BASE}/${id}/dispatch`,
      { version },
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  receive(id: number, payload: StockTransferReceivePayload, idempotencyKey: string) {
    return api.post<StockTransferResponse>(
      `${BASE}/${id}/receive`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  cancel(id: number, version: number, cancelReason: string) {
    return api.post<StockTransferResponse>(`${BASE}/${id}/cancel`, {
      version,
      cancel_reason: cancelReason,
    });
  },
};
