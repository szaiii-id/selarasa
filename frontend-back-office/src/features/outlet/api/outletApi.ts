import api from '@/shared/api/axios';
import type { OutletDetail } from '@shared/types/outlet';

export const outletApi = {
  list: () => api.get('/backoffice/outlets'),
  show: (id: number) => api.get(`/backoffice/outlets/${id}`),
  create: (payload: Record<string, unknown>) => api.post('/backoffice/outlets', payload),
  update: (id: number, payload: Record<string, unknown>) => api.put(`/backoffice/outlets/${id}`, payload),
  getUserOutlets: (userId: string) => api.get(`/backoffice/users/${userId}/outlets`),
  updateUserOutlets: (userId: string, payload: { outlet_ids: number[]; primary_outlet_id?: number | null }) =>
    api.put(`/backoffice/users/${userId}/outlets`, payload),
};
