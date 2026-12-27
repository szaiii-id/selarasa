import api from '@/shared/api/axios';
import type {
  OfflineIssueListParams,
  OfflineIssueMeta,
  OfflinePosDevice,
  OfflineSyncActionResult,
  OfflineSyncIssue,
} from '../types/offlineSync';

const BASE = '/backoffice/offline-sync';

interface SingleResponse<T> {
  message?: string;
  data: T;
}

export const offlineSyncApi = {
  listDevices() {
    return api.get<SingleResponse<OfflinePosDevice[]>>(`${BASE}/devices`);
  },

  deactivateDevice(id: number, payload: { reason?: string | null } = {}) {
    return api.post<SingleResponse<OfflinePosDevice>>(`${BASE}/devices/${id}/deactivate`, payload);
  },

  listIssues(params: OfflineIssueListParams = {}) {
    return api.get<{ data: OfflineSyncIssue[]; meta: OfflineIssueMeta }>(`${BASE}/issues`, {
      params,
    });
  },

  retryStockDeduction(id: number) {
    return api.post<OfflineSyncActionResult>(
      `${BASE}/issues/${id}/retry-stock-deduction`,
    );
  },

  resolveIssue(id: number, payload: { resolution_note: string }) {
    return api.post<OfflineSyncActionResult>(`${BASE}/issues/${id}/resolve`, payload);
  },
};
