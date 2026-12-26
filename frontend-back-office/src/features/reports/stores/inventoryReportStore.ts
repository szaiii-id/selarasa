import { defineStore } from 'pinia';
import { ref } from 'vue';
import { inventoryReportApi } from '@/features/reports/api/inventoryReportApi';
import {
  getCsvExportErrorMessage,
  resolveDownloadFilename,
  triggerBlobDownload,
} from '@/features/reports/utils/csvDownload';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  InventoryAdjustmentsResponse,
  InventoryReportExportType,
  InventoryReportFilters,
  InventoryStockCardResponse,
  InventorySummaryResponse,
  InventoryVarianceResponse,
  InventoryWasteResponse,
} from '@shared/types/report';

const loadError = (error: unknown, fallback: string): string => {
  if (isApiError(error) && error.response?.status === 409) {
    const message = error.response.data?.message ?? '';
    if (message.includes('outlet_inactive')) {
      return 'Outlet aktif sedang nonaktif. Laporan inventory hanya dapat dibuka admin sebagai audit baca saja.';
    }
  }

  return getErrorMessage(error, fallback);
};

export const useInventoryReportStore = defineStore('inventoryReport', () => {
  const summary = ref<InventorySummaryResponse | null>(null);
  const adjustments = ref<InventoryAdjustmentsResponse | null>(null);
  const waste = ref<InventoryWasteResponse | null>(null);
  const variance = ref<InventoryVarianceResponse | null>(null);
  const stockCard = ref<InventoryStockCardResponse | null>(null);

  const isLoading = ref(false);
  const isExporting = ref(false);
  const errorMessage = ref<string | null>(null);

  const clearError = (): void => {
    errorMessage.value = null;
  };

  const runLoad = async (
    request: () => Promise<void>,
    fallback: string,
  ): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      await request();
      return true;
    } catch (error: unknown) {
      errorMessage.value = loadError(error, fallback);
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadSummary = async (params: InventoryReportFilters = {}): Promise<boolean> =>
    runLoad(async () => {
      summary.value = (await inventoryReportApi.summary(params)).data;
    }, 'Gagal memuat ringkasan mutasi inventory.');

  const loadAdjustments = async (params: InventoryReportFilters = {}): Promise<boolean> =>
    runLoad(async () => {
      adjustments.value = (await inventoryReportApi.adjustments(params)).data;
    }, 'Gagal memuat opname dan penyesuaian.');

  const loadWaste = async (params: InventoryReportFilters = {}): Promise<boolean> =>
    runLoad(async () => {
      waste.value = (await inventoryReportApi.waste(params)).data;
    }, 'Gagal memuat laporan waste dan shrinkage.');

  const loadVariance = async (params: InventoryReportFilters = {}): Promise<boolean> =>
    runLoad(async () => {
      variance.value = (await inventoryReportApi.variance(params)).data;
    }, 'Gagal memuat laporan variansi BOM.');

  const loadStockCard = async (params: InventoryReportFilters = {}): Promise<boolean> =>
    runLoad(async () => {
      stockCard.value = (await inventoryReportApi.stockCard(params)).data;
    }, 'Gagal memuat kartu stok.');

  const exportCsv = async (
    type: InventoryReportExportType,
    params: InventoryReportFilters = {},
  ): Promise<boolean> => {
    isExporting.value = true;
    errorMessage.value = null;

    try {
      const response = await inventoryReportApi.exportCsv(type, params);
      const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8' });
      const filename = resolveDownloadFilename(
        response.headers,
        `laporan-inventory-${type}.csv`,
      );
      triggerBlobDownload(blob, filename);
      return true;
    } catch (error: unknown) {
      errorMessage.value = await getCsvExportErrorMessage(
        error,
        'Gagal mengekspor laporan inventory.',
      );
      return false;
    } finally {
      isExporting.value = false;
    }
  };

  const resetStockCard = (): void => {
    stockCard.value = null;
  };

  return {
    summary,
    adjustments,
    waste,
    variance,
    stockCard,
    isLoading,
    isExporting,
    errorMessage,
    clearError,
    loadSummary,
    loadAdjustments,
    loadWaste,
    loadVariance,
    loadStockCard,
    exportCsv,
    resetStockCard,
  };
});
