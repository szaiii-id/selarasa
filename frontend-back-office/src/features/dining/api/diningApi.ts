import api from '@/shared/api/axios';

/**
 * Back Office dining & open bill endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Dining\*.
 */
export const diningApi = {
  areas() {
    return api.get('/backoffice/dining-areas');
  },
  createArea(payload: Record<string, unknown>) {
    return api.post('/backoffice/dining-areas', payload);
  },
  updateArea(id: number, payload: Record<string, unknown>) {
    return api.put(`/backoffice/dining-areas/${id}`, payload);
  },

  tables() {
    return api.get('/backoffice/dining-tables');
  },
  createTable(payload: Record<string, unknown>) {
    return api.post('/backoffice/dining-tables', payload);
  },
  updateTable(id: number, payload: Record<string, unknown>) {
    return api.put(`/backoffice/dining-tables/${id}`, payload);
  },

  bills(params: Record<string, unknown> = {}) {
    return api.get('/backoffice/open-bills', { params });
  },
  bill(id: number) {
    return api.get(`/backoffice/open-bills/${id}`);
  },
  forceCancel(id: number, payload: Record<string, unknown>, idempotencyKey: string) {
    return api.post(`/backoffice/open-bills/${id}/force-cancel`, payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  events(params: Record<string, unknown> = {}) {
    return api.get('/backoffice/open-bill-events', { params });
  },

  settings() {
    return api.get('/backoffice/dining/settings');
  },
  updateSettings(payload: Record<string, unknown>) {
    return api.put('/backoffice/dining/settings', payload);
  },
};
