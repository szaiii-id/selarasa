import { defineStore } from 'pinia';
import { ref } from 'vue';
import {
  getCsvExportErrorMessage,
  resolveDownloadFilename,
  triggerBlobDownload,
} from '@/features/reports/utils/csvDownload';
import { purchasingApi } from '../api/purchasingApi';
import { usePurchasingFeedback } from './purchasingFeedback';
import type { ApAgingResponse, PurchasingListFilters } from '../types/purchasing';

export const useApAgingStore = defineStore('apAging', () => {
  const report = ref<ApAgingResponse | null>(null);
  const isLoading = ref(false);
  const isExporting = ref(false);
  const feedback = usePurchasingFeedback();

  const fetchReport = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isLoading.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.getApAging(params);
      report.value = response.data;
      return true;
    } catch (error: unknown) {
      report.value = null;
      feedback.handleError(error, 'Gagal memuat laporan AP Aging.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const exportCsv = async (params: PurchasingListFilters = {}): Promise<boolean> => {
    isExporting.value = true;
    feedback.clearErrors();
    try {
      const response = await purchasingApi.exportApAging(params);
      const blob = new Blob([response.data], { type: 'text/csv;charset=utf-8' });
      const filename = resolveDownloadFilename(response.headers, 'ap-aging.csv');
      triggerBlobDownload(blob, filename);
      return true;
    } catch (error: unknown) {
      feedback.errorMessage.value = await getCsvExportErrorMessage(
        error,
        'Gagal mengekspor laporan AP Aging.',
      );
      return false;
    } finally {
      isExporting.value = false;
    }
  };

  return {
    report,
    isLoading,
    isExporting,
    ...feedback,
    fetchReport,
    exportCsv,
  };
});
