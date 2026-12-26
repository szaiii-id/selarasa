import api from '@/shared/api/axios';
import type {
  CreatePrintJobPayload,
  PrintJob,
  PrintJobActionPayload,
  PrintingConfig,
} from '@shared/types/printing';

export const printingApi = {
  getConfig() {
    return api.get<{ data: PrintingConfig }>('/pos/printing/config');
  },

  createJob(payload: CreatePrintJobPayload, idempotencyKey: string) {
    return api.post<{ data: PrintJob[] }>(
      '/pos/print-jobs',
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    );
  },

  reportResult(
    id: number,
    payload: { status: 'printed' | 'failed'; error_code?: string | null; error_message?: string | null },
  ) {
    return api.post<{ data: PrintJob }>(`/pos/print-jobs/${id}/result`, payload);
  },

  reprint(id: number, payload: PrintJobActionPayload) {
    return api.post<{ message: string; data: PrintJob }>(`/pos/print-jobs/${id}/reprint`, payload);
  },

  openDrawerForJob(id: number, payload: PrintJobActionPayload) {
    return api.post<{ message: string; data: PrintJob }>(`/pos/print-jobs/${id}/open-drawer`, payload);
  },

  openDrawer(payload: PrintJobActionPayload) {
    return api.post<{ message: string; data: PrintJob }>('/pos/printing/open-drawer', payload);
  },
};
