import { defineStore } from 'pinia';
import { ref } from 'vue';
import { consolidatedReportApi } from '../api/consolidatedReportApi';
import {
  getCsvExportErrorMessage,
  resolveDownloadFilename,
  triggerBlobDownload,
} from '@/features/reports/utils/csvDownload';
import { getErrorMessage } from '@shared/utils/getErrorMessage';
import type {
  ConsolidatedInventoryResponse,
  ConsolidatedReportFilters,
  ConsolidatedSalesResponse,
} from '../types/consolidated';

export const useConsolidatedReportStore = defineStore('consolidatedReport', () => {
  const sales = ref<ConsolidatedSalesResponse | null>(null);
  const inventory = ref<ConsolidatedInventoryResponse | null>(null);
  const isLoading = ref(false);
  const isExporting = ref(false);
  const errorMessage = ref<string | null>(null);

  const loadSales = async (params: ConsolidatedReportFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      sales.value = (await consolidatedReportApi.sales(params)).data;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat laporan konsolidasi penjualan.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadInventory = async (params: ConsolidatedReportFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    errorMessage.value = null;

    try {
      inventory.value = (await consolidatedReportApi.inventory(params)).data;
      return true;
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat laporan konsolidasi stok.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const exportCsv = async (
    kind: 'sales' | 'inventory',
    params: ConsolidatedReportFilters = {},
  ): Promise<boolean> => {
    isExporting.value = true;
    errorMessage.value = null;

    try {
      const response = await consolidatedReportApi.exportCsv(kind, params);
      const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8' });
      const filename = resolveDownloadFilename(
        response.headers,
        `laporan-konsolidasi-${kind}.csv`,
      );
      triggerBlobDownload(blob, filename);
      return true;
    } catch (error: unknown) {
      errorMessage.value = await getCsvExportErrorMessage(
        error,
        'Gagal mengekspor laporan konsolidasi.',
      );
      return false;
    } finally {
      isExporting.value = false;
    }
  };

  return {
    sales,
    inventory,
    isLoading,
    isExporting,
    errorMessage,
    loadSales,
    loadInventory,
    exportCsv,
  };
});
