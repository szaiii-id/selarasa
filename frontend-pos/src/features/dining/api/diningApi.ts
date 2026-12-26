import api from '@/shared/api/axios';
import type {
  DiningAreaWithTables,
  OpenBill,
  OpenBillEqualSplitResult,
  OpenBillQuote,
  OpenBillSplitResult,
} from '@shared/types/dining';

/**
 * POS Open Bill & dining endpoints.
 * Backend: App\Http\Controllers\Api\V1\Pos\Dining\DiningController.
 */
export const diningApi = {
  areas() {
    return api.get<{ data: DiningAreaWithTables[] }>('/pos/dining-areas');
  },

  bills(params: Record<string, unknown> = {}) {
    return api.get('/pos/open-bills', { params });
  },

  show(id: number) {
    return api.get<{ data: OpenBill }>(`/pos/open-bills/${id}`);
  },

  open(payload: { channel_id: number; dining_table_id?: number | null; guest_label?: string | null }) {
    return api.post<{ data: OpenBill }>('/pos/open-bills', payload);
  },

  addItem(id: number, payload: Record<string, unknown>) {
    return api.post(`/pos/open-bills/${id}/items`, payload);
  },

  updateItem(id: number, itemId: number, payload: Record<string, unknown>) {
    return api.put(`/pos/open-bills/${id}/items/${itemId}`, payload);
  },

  removeItem(id: number, itemId: number, expectedVersion: number) {
    return api.delete(`/pos/open-bills/${id}/items/${itemId}`, { data: { expected_version: expectedVersion } });
  },

  fire(id: number, expectedVersion: number, idempotencyKey: string) {
    return api.post(
      `/pos/open-bills/${id}/rounds/fire`,
      { expected_version: expectedVersion },
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  voidItem(id: number, itemId: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post(`/pos/open-bills/${id}/items/${itemId}/void`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  moveTable(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post(`/pos/open-bills/${id}/move-table`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  merge(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post(`/pos/open-bills/${id}/merge`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  moveGroup(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post<{ data: OpenBill }>(`/pos/open-bills/${id}/move-group`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  equalSplit(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post<{ data: OpenBillEqualSplitResult }>(`/pos/open-bills/${id}/equal-split`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  printProforma(id: number, payload: Record<string, unknown> = {}) {
    return api.post(`/pos/open-bills/${id}/print-proforma`, payload);
  },

  split(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post<{ data: OpenBillSplitResult }>(`/pos/open-bills/${id}/split`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  cancel(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post(`/pos/open-bills/${id}/cancel`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  quote(id: number) {
    return api.post<{ data: OpenBillQuote }>(`/pos/open-bills/${id}/quote`);
  },

  settle(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post(`/pos/open-bills/${id}/settle`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },
};
