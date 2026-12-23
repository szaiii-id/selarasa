import api from '@/shared/api/axios';
import type {
  DashboardReport,
  InventoryOverview,
  ProductReportResponse,
  ReportFilters,
  SalesReport,
  ShiftReportResponse,
} from '@shared/types/report';

/**
 * Back Office report endpoints.
 * Backend: App\Http\Controllers\Api\V1\BackOffice\Report\ReportController.
 */
export const reportApi = {
  dashboard(params: ReportFilters = {}) {
    return api.get<{ data: DashboardReport }>('/backoffice/reports/dashboard', { params });
  },

  sales(params: ReportFilters = {}) {
    return api.get<{ data: SalesReport }>('/backoffice/reports/sales', { params });
  },

  products(params: ReportFilters = {}) {
    return api.get<{ data: ProductReportResponse['data']; meta: ProductReportResponse['meta']; period: ProductReportResponse['period'] }>(
      '/backoffice/reports/products',
      { params },
    );
  },

  shifts(params: ReportFilters = {}) {
    return api.get<{
      period: ShiftReportResponse['period'];
      summary: ShiftReportResponse['summary'];
      data: ShiftReportResponse['data'];
      meta: ShiftReportResponse['meta'];
    }>('/backoffice/reports/shifts', { params });
  },

  inventoryOverview() {
    return api.get<{ data: InventoryOverview }>('/backoffice/reports/inventory-overview');
  },

  exportCsv(type: 'sales' | 'products' | 'shifts', params: ReportFilters = {}) {
    return api.get<Blob>(`/backoffice/reports/${type}/export`, {
      params,
      responseType: 'blob',
    });
  },
};
