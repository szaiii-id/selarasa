import { defineStore } from 'pinia';
import { ref } from 'vue';
import { printingApi } from '../api/printingApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type { PrintingConfig, PrintJob } from '@shared/types/printing';

export type BridgeStatus = 'unknown' | 'online' | 'offline';

export interface PrintFailure {
  id: string;
  title: string;
  message: string;
  errorCode: string | null;
  job: PrintJob | null;
}

export const usePrintingStore = defineStore('printing', () => {
  const config = ref<PrintingConfig | null>(null);
  const recentJobs = ref<PrintJob[]>([]);
  const failures = ref<PrintFailure[]>([]);
  const bridgeStatus = ref<BridgeStatus>('unknown');
  const isConfigLoading = ref(false);
  const configError = ref<string | null>(null);

  const loadConfig = async (): Promise<boolean> => {
    isConfigLoading.value = true;
    configError.value = null;
    try {
      config.value = (await printingApi.getConfig()).data.data;
      return true;
    } catch (error: unknown) {
      configError.value = isApiError(error)
        ? (error.response?.data as { message?: string } | undefined)?.message ?? 'Gagal memuat konfigurasi printer.'
        : getErrorMessage(error, 'Gagal memuat konfigurasi printer.');
      return false;
    } finally {
      isConfigLoading.value = false;
    }
  };

  const addRecentJob = (job: PrintJob): void => {
    const without = recentJobs.value.filter((item) => item.id !== job.id);
    recentJobs.value = [job, ...without].slice(0, 20);
  };

  const updateRecentJob = (job: PrintJob): void => {
    const index = recentJobs.value.findIndex((item) => item.id === job.id);
    if (index === -1) return;
    const current = recentJobs.value[index]!;
    recentJobs.value[index] = { ...current, ...job, content_base64: current.content_base64 };
  };

  const addFailure = (failure: Omit<PrintFailure, 'id'> & { id?: string }): string => {
    const id = failure.id ?? `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    failures.value = [...failures.value.filter((item) => item.id !== id), { ...failure, id }];
    return id;
  };

  const removeFailure = (id: string): void => {
    failures.value = failures.value.filter((item) => item.id !== id);
  };

  const removeFailureForJob = (jobId: number): void => {
    failures.value = failures.value.filter((item) => item.job?.id !== jobId);
  };

  const setBridgeStatus = (status: BridgeStatus): void => {
    bridgeStatus.value = status;
  };

  return {
    config,
    recentJobs,
    failures,
    bridgeStatus,
    isConfigLoading,
    configError,
    loadConfig,
    addRecentJob,
    updateRecentJob,
    addFailure,
    removeFailure,
    removeFailureForJob,
    setBridgeStatus,
  };
});
