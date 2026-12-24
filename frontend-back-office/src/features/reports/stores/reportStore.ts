import { defineStore } from 'pinia';
import { ref } from 'vue';
import { reportApi } from '@/features/reports/api/reportApi';
import {
  getCsvExportErrorMessage,
  resolveDownloadFilename,
  triggerBlobDownload,
} from '@/features/reports/utils/csvDownload';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import type {
  DashboardReport,
  InventoryOverview,
  ProductReportResponse,
  ReportFilters,
  SalesReport,
  ShiftReportResponse,
} from '@shared/types/report';

const defaultFilters = (): ReportFilters => ({ preset: 'today' });

/**
 * Back Office report state: one loader per report, a shared filter object and
 * a single error channel. Data is only cached while the page is open.
 */
export const useReportStore = defineStore('report', () => {
  const filters = ref<ReportFilters>(defaultFilters());
  const dashboard = ref<DashboardReport | null>(null);
  const sales = ref<SalesReport | null>(null);
  const products = ref<ProductReportResponse | null>(null);
  const shifts = ref<ShiftReportResponse | null>(null);
  const inventoryOverview = ref<InventoryOverview | null>(null);

  const isLoading = ref(false);
  const errorMessage = ref<string | null>(null);

  const setFilters = (next: ReportFilters): void => {
    filters.value = { ...filters.value, ...next };
  };

  const loadDashboard = async (params: ReportFilters = filters.value): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      dashboard.value = (await reportApi.dashboard(params)).data.data;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat dashboard.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadSales = async (params: ReportFilters = filters.value): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      sales.value = (await reportApi.sales(params)).data.data;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat laporan penjualan.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadProducts = async (params: ReportFilters = filters.value): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const response = await reportApi.products(params);
      products.value = { data: response.data.data, meta: response.data.meta, period: response.data.period };
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat laporan produk.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadShifts = async (params: ReportFilters = filters.value): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      const response = await reportApi.shifts(params);
      shifts.value = response.data;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat rekap kas shift.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadInventoryOverview = async (): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      inventoryOverview.value = (await reportApi.inventoryOverview()).data.data;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat ringkasan gudang.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const exportCsv = async (type: 'sales' | 'products' | 'shifts'): Promise<boolean> => {
    errorMessage.value = null;

    try {
      const response = await reportApi.exportCsv(type, filters.value);
      const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8' });
      const filename = resolveDownloadFilename(response.headers, `laporan-${type}.csv`);
      triggerBlobDownload(blob, filename);
      return true;
    } catch (error: unknown) {
      errorMessage.value = await getCsvExportErrorMessage(error, 'Gagal mengekspor laporan.');
      return false;
    }
  };

  return {
    filters,
    dashboard,
    sales,
    products,
    shifts,
    inventoryOverview,
    isLoading,
    errorMessage,
    setFilters,
    loadDashboard,
    loadSales,
    loadProducts,
    loadShifts,
    loadInventoryOverview,
    exportCsv,
  };
});
