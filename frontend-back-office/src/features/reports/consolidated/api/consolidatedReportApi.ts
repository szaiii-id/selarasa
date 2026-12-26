import api from '@/shared/api/axios';
import type {
  ConsolidatedInventoryResponse,
  ConsolidatedReportFilters,
  ConsolidatedSalesResponse,
} from '../types/consolidated';

const BASE = '/backoffice/reports/consolidated';

export const consolidatedReportApi = {
  sales(params: ConsolidatedReportFilters = {}) {
    return api.get<ConsolidatedSalesResponse>(`${BASE}/sales`, { params });
  },

  inventory(params: ConsolidatedReportFilters = {}) {
    return api.get<ConsolidatedInventoryResponse>(`${BASE}/inventory`, { params });
  },

  exportCsv(kind: 'sales' | 'inventory', params: ConsolidatedReportFilters = {}) {
    return api.get<Blob>(`${BASE}/${kind}/export`, {
      params,
      responseType: 'blob',
    });
  },
};
