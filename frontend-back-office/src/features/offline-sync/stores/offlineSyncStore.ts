import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { offlineSyncApi } from '../api/offlineSyncApi';
import {
  parseOfflineSyncError,
  type OfflineSyncErrorInfo,
} from '../utils/offlineSyncDisplay';
import type {
  OfflineIssueListParams,
  OfflineIssueMeta,
  OfflinePosDevice,
  OfflineSyncActionResult,
  OfflineSyncIssue,
} from '../types/offlineSync';

const emptyMeta = (): OfflineIssueMeta => ({
  current_page: 1,
  last_page: 1,
  per_page: 20,
  total: 0,
  open_needs_review: 0,
});

export const useOfflineSyncStore = defineStore('offlineSync', () => {
  const devices = ref<OfflinePosDevice[]>([]);
  const issues = ref<OfflineSyncIssue[]>([]);
  const meta = ref<OfflineIssueMeta>(emptyMeta());

  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorCode = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});
  const notice = ref<string | null>(null);

  const openNeedsReview = computed(() => meta.value.open_needs_review);
  const validationText = computed(() => Object.values(validationErrors.value).flat().join(' '));

  const applyError = (error: unknown, fallback: string): OfflineSyncErrorInfo => {
    const info = parseOfflineSyncError(error, fallback);
    errorMessage.value = info.message;
    errorCode.value = info.code;
    validationErrors.value = info.errors;
    return info;
  };

  const clearFeedback = (): void => {
    errorMessage.value = null;
    errorCode.value = null;
    validationErrors.value = {};
    notice.value = null;
  };

  const fetchDevices = async (): Promise<boolean> => {
    isLoading.value = true;
    clearFeedback();

    try {
      const response = await offlineSyncApi.listDevices();
      devices.value = response.data.data ?? [];
      return true;
    } catch (error: unknown) {
      applyError(error, 'Gagal memuat daftar perangkat kasir.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const deactivateDevice = async (id: number, reason?: string | null): Promise<boolean> => {
    isSaving.value = true;
    clearFeedback();

    try {
      const payload: { reason?: string } = {};
      if (reason !== undefined && reason !== null && reason.trim() !== '') {
        payload.reason = reason.trim();
      }
      const response = await offlineSyncApi.deactivateDevice(id, payload);
      const updated = response.data.data;
      devices.value = devices.value.map((device) => (device.id === updated.id ? updated : device));
      notice.value = `Perangkat ${updated.device_code} dinonaktifkan.`;
      return true;
    } catch (error: unknown) {
      applyError(error, 'Gagal menonaktifkan perangkat kasir.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const fetchIssues = async (
    params: OfflineIssueListParams = {},
    preserveFeedback = false,
  ): Promise<boolean> => {
    isLoading.value = true;
    if (!preserveFeedback) clearFeedback();

    try {
      const response = await offlineSyncApi.listIssues(params);
      issues.value = response.data.data ?? [];
      meta.value = response.data.meta ?? emptyMeta();
      return true;
    } catch (error: unknown) {
      applyError(error, 'Gagal memuat antrean review offline.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const retryStockDeduction = async (id: number): Promise<OfflineSyncActionResult | null> => {
    isSaving.value = true;
    clearFeedback();

    try {
      const response = await offlineSyncApi.retryStockDeduction(id);
      const result = response.data as OfflineSyncActionResult;
      notice.value = result.message || 'Stok berhasil dipotong ulang.';
      return result;
    } catch (error: unknown) {
      applyError(error, 'Gagal memotong ulang stok order offline.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const resolveIssue = async (
    id: number,
    resolutionNote: string,
  ): Promise<OfflineSyncActionResult | null> => {
    const note = resolutionNote.trim();
    if (note === '') {
      errorMessage.value = 'Catatan penyelesaian wajib diisi.';
      validationErrors.value = { resolution_note: ['Catatan penyelesaian wajib diisi.'] };
      return null;
    }

    isSaving.value = true;
    clearFeedback();

    try {
      const response = await offlineSyncApi.resolveIssue(id, { resolution_note: note });
      const result = response.data as OfflineSyncActionResult;
      notice.value = result.message || 'Issue offline ditandai selesai.';
      return result;
    } catch (error: unknown) {
      applyError(error, 'Gagal menandai issue offline sebagai selesai.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    devices,
    issues,
    meta,
    openNeedsReview,
    isLoading,
    isSaving,
    errorMessage,
    errorCode,
    validationErrors,
    validationText,
    notice,
    clearFeedback,
    fetchDevices,
    deactivateDevice,
    fetchIssues,
    retryStockDeduction,
    resolveIssue,
  };
});
