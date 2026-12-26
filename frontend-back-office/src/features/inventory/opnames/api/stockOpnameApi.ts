import api from '@/shared/api/axios';
import type {
  StockOpnameCreatePayload,
  StockOpnameItemPayload,
  StockOpnameListResponse,
  StockOpnameLookupMaterial,
  StockOpnameLookupUnit,
  StockOpnameResponse,
} from '../types/stockOpname';

const BASE = '/backoffice/inventory/opnames';

export const stockOpnameApi = {
  list(params: Record<string, unknown> = {}) {
    return api.get<StockOpnameListResponse>(BASE, { params });
  },

  show(id: number) {
    return api.get<StockOpnameResponse>(`${BASE}/${id}`);
  },

  create(payload: StockOpnameCreatePayload) {
    return api.post<StockOpnameResponse>(BASE, payload);
  },

  updateItems(id: number, version: number, items: StockOpnameItemPayload[]) {
    return api.put<StockOpnameResponse>(`${BASE}/${id}/items`, { version, items });
  },

  start(id: number, version?: number) {
    return api.post<StockOpnameResponse>(`${BASE}/${id}/start`, version ? { version } : {});
  },

  refreshSnapshot(id: number, version?: number) {
    return api.post<StockOpnameResponse>(`${BASE}/${id}/refresh-snapshot`, version ? { version } : {});
  },

  submit(id: number, version?: number) {
    return api.post<StockOpnameResponse>(`${BASE}/${id}/submit`, version ? { version } : {});
  },

  reject(id: number, version: number, rejectionReason: string) {
    return api.post<StockOpnameResponse>(`${BASE}/${id}/reject`, {
      version,
      rejection_reason: rejectionReason,
    });
  },

  cancel(id: number, version: number, cancelReason: string) {
    return api.post<StockOpnameResponse>(`${BASE}/${id}/cancel`, {
      version,
      cancel_reason: cancelReason,
    });
  },

  approve(id: number, version: number, idempotencyKey: string) {
    return api.post<StockOpnameResponse>(
      `${BASE}/${id}/approve`,
      { version },
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  materials(params: Record<string, unknown> = {}) {
    return api.get<{ data: StockOpnameLookupMaterial[] }>('/backoffice/inventory/materials', { params });
  },

  units(params: Record<string, unknown> = {}) {
    return api.get<{ data: StockOpnameLookupUnit[] }>('/backoffice/inventory/units', { params });
  },
};
