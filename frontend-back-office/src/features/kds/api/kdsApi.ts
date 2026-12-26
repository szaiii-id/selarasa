import api from '@/shared/api/axios';
import type {
  KdsStation,
  KdsStationPayload,
  KdsStationRoute,
  KdsStationRoutePayload,
} from '@shared/types/kds';

/**
 * Back Office KDS station and routing override endpoints (PRD-SR-KDS-001).
 * The active outlet is sent automatically via X-Outlet-Id by shared axios.
 */
export const kdsApi = {
  listStations() {
    return api.get<{ data: KdsStation[] }>('/backoffice/kds/stations');
  },

  createStation(payload: KdsStationPayload) {
    return api.post<{ message: string; data: KdsStation }>('/backoffice/kds/stations', payload);
  },

  updateStation(id: number, payload: KdsStationPayload & { expected_version: number }) {
    return api.put<{ message: string; data: KdsStation }>(`/backoffice/kds/stations/${id}`, payload);
  },

  deleteStation(id: number, payload: { expected_version: number; detach_routes?: boolean }) {
    return api.delete<{ message: string; data: KdsStation }>(`/backoffice/kds/stations/${id}`, {
      data: payload,
    });
  },

  listRoutes() {
    return api.get<{ data: KdsStationRoute[] }>('/backoffice/kds/routes');
  },

  replaceRoutes(routes: KdsStationRoutePayload[]) {
    return api.put<{ message: string; data: KdsStationRoute[] }>('/backoffice/kds/routes', {
      routes,
    });
  },
};
