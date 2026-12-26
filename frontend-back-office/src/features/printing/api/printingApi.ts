import api from '@/shared/api/axios';
import type {
  OutletPrinter,
  OutletPrinterPayload,
  PrintJob,
  PrintJobActionPayload,
  PrintJobListMeta,
  PrintStationRoute,
  PrintStationRoutePayload,
} from '@shared/types/printing';

export const printingApi = {
  listPrinters() {
    return api.get<{ data: OutletPrinter[] }>('/backoffice/printers');
  },

  createPrinter(payload: OutletPrinterPayload) {
    return api.post<{ message: string; data: OutletPrinter }>('/backoffice/printers', payload);
  },

  updatePrinter(id: number, payload: OutletPrinterPayload & { expected_version: number }) {
    return api.put<{ message: string; data: OutletPrinter }>(`/backoffice/printers/${id}`, payload);
  },

  deletePrinter(id: number, expectedVersion: number) {
    return api.delete<{ message: string }>(`/backoffice/printers/${id}`, {
      data: { expected_version: expectedVersion },
    });
  },

  testPrint(id: number) {
    return api.post<{ message: string; data: PrintJob }>(`/backoffice/printers/${id}/test-print`);
  },

  listRoutes() {
    return api.get<{ data: PrintStationRoute[] }>('/backoffice/print-station-routes');
  },

  createRoute(payload: PrintStationRoutePayload) {
    return api.post<{ message: string; data: PrintStationRoute }>('/backoffice/print-station-routes', payload);
  },

  updateRoute(id: number, payload: PrintStationRoutePayload & { expected_version: number }) {
    return api.put<{ message: string; data: PrintStationRoute }>(
      `/backoffice/print-station-routes/${id}`,
      payload,
    );
  },

  deleteRoute(id: number, expectedVersion: number) {
    return api.delete<{ message: string }>(`/backoffice/print-station-routes/${id}`, {
      data: { expected_version: expectedVersion },
    });
  },

  listJobs(params: Record<string, unknown> = {}) {
    return api.get<{ data: PrintJob[]; meta: PrintJobListMeta }>('/backoffice/print-jobs', { params });
  },

  showJob(id: number) {
    return api.get<{ data: PrintJob }>(`/backoffice/print-jobs/${id}`);
  },

  reprint(id: number, payload: PrintJobActionPayload) {
    return api.post<{ message: string; data: PrintJob }>(`/backoffice/print-jobs/${id}/reprint`, {
      reason: payload.reason,
    });
  },

  openDrawer(id: number, payload: PrintJobActionPayload) {
    return api.post<{ message: string; data: PrintJob }>(`/backoffice/print-jobs/${id}/open-drawer`, {
      reason: payload.reason,
    });
  },
};
