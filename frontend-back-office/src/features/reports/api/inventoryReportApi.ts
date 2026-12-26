import api from '@/shared/api/axios';
import type {
  InventoryAdjustmentsResponse,
  InventoryReportExportType,
  InventoryReportFilters,
  InventoryStockCardResponse,
  InventorySummaryResponse,
  InventoryVarianceResponse,
  InventoryWasteResponse,
} from '@shared/types/report';

const BASE = '/backoffice/reports/inventory';

export const inventoryReportApi = {
  summary(params: InventoryReportFilters = {}) {
    return api.get<InventorySummaryResponse>(`${BASE}/summary`, { params });
  },

  adjustments(params: InventoryReportFilters = {}) {
    return api.get<InventoryAdjustmentsResponse>(`${BASE}/adjustments`, { params });
  },

  waste(params: InventoryReportFilters = {}) {
    return api.get<InventoryWasteResponse>(`${BASE}/waste`, { params });
  },

  variance(params: InventoryReportFilters = {}) {
    return api.get<InventoryVarianceResponse>(`${BASE}/variance`, { params });
  },

  stockCard(params: InventoryReportFilters = {}) {
    return api.get<InventoryStockCardResponse>(`${BASE}/stock-card`, { params });
  },

  exportCsv(type: InventoryReportExportType, params: InventoryReportFilters = {}) {
    return api.get<Blob>(`${BASE}/export`, {
      params: { ...params, type },
      responseType: 'blob',
    });
  },
};
