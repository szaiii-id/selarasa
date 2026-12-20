import { defineStore } from 'pinia';
import { ref } from 'vue';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { approvalApi } from '../api/approvalApi';
import type {
  InventorySetting,
  MovementRequestFilters,
  StockMovementRequest,
} from '../types/approval';

interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

/**
 * Store antrean Persetujuan Biaya + pengaturan ambang deviasi.
 *
 * `pendingCount` dipakai bersama oleh badge sidebar dan tab halaman,
 * sehingga satu sumber angka untuk keduanya.
 */
export const useCostApprovalStore = defineStore('costApproval', () => {
  // ==========================================
  // STATE
  // ==========================================
  const requests = ref<StockMovementRequest[]>([]);
  const settings = ref<InventorySetting | null>(null);
  const pendingCount = ref<number>(0);

  const isLoading = ref<boolean>(false);
  const isLoadingSettings = ref<boolean>(false);
  const isSavingSettings = ref<boolean>(false);
  const isReviewing = ref<boolean>(false);
  const reviewingId = ref<number | null>(null);

  const errorMessage = ref<string | null>(null);
  const settingsErrorMessage = ref<string | null>(null);
  const reviewErrorMessage = ref<string | null>(null);

  const validationErrors = ref<Record<string, string[]>>({});
  const settingsErrors = ref<Record<string, string[]>>({});
  const reviewErrors = ref<Record<string, string[]>>({});

  const pagination = ref<PaginationMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 15,
    total: 0,
  });

  // ==========================================
  // HELPERS
  // ==========================================
  const clearErrors = (): void => {
    errorMessage.value = null;
    validationErrors.value = {};
  };

  const clearReviewErrors = (): void => {
    reviewErrorMessage.value = null;
    reviewErrors.value = {};
  };

  const clearSettingsErrors = (): void => {
    settingsErrorMessage.value = null;
    settingsErrors.value = {};
  };

  const captureValidation = (
    error: unknown,
    target: typeof validationErrors,
  ): boolean => {
    if (isApiError(error) && error.response?.status === 422) {
      target.value =
        (error.response.data as { errors?: Record<string, string[]> })?.errors ?? {};
      return true;
    }

    return false;
  };

  // ==========================================
  // DAFTAR PENGAJUAN
  // ==========================================
  const fetchRequests = async (filters: MovementRequestFilters = {}): Promise<void> => {
    isLoading.value = true;
    clearErrors();

    try {
      const response = await approvalApi.getRequests(filters);
      requests.value = response.data.data;

      if (response.data.meta) {
        pagination.value = {
          current_page: response.data.meta.current_page,
          last_page: response.data.meta.last_page,
          per_page: response.data.meta.per_page,
          total: response.data.meta.total,
        };
      }
    } catch (error: unknown) {
      errorMessage.value = getErrorMessage(error, 'Gagal memuat pengajuan biaya.');
    } finally {
      isLoading.value = false;
    }
  };

  /**
   * Hitung ulang jumlah pengajuan yang menunggu. Gagal secara senyap:
   * badge sidebar tidak boleh memunculkan error atau mengganggu halaman.
   */
  const refreshPendingCount = async (): Promise<void> => {
    try {
      const response = await approvalApi.getRequests({
        status: 'pending',
        per_page: 1,
        page: 1,
      });
      pendingCount.value = Number(response.data.meta?.total ?? 0);
    } catch {
      // Diamkan: badge hanya tidak diperbarui.
    }
  };

  // ==========================================
  // REVIEW: APPROVE / REJECT
  // ==========================================
  const approveRequest = async (id: number, note: string): Promise<boolean> => {
    isReviewing.value = true;
    reviewingId.value = id;
    clearReviewErrors();

    try {
      const trimmed = note.trim();
      await approvalApi.approveRequest(id, trimmed ? { review_note: trimmed } : {});
      await refreshPendingCount();
      return true;
    } catch (error: unknown) {
      if (!captureValidation(error, reviewErrors)) {
        reviewErrorMessage.value = getErrorMessage(error, 'Gagal menyetujui pengajuan.');
      }
      return false;
    } finally {
      isReviewing.value = false;
      reviewingId.value = null;
    }
  };

  const rejectRequest = async (id: number, note: string): Promise<boolean> => {
    isReviewing.value = true;
    reviewingId.value = id;
    clearReviewErrors();

    try {
      await approvalApi.rejectRequest(id, { review_note: note.trim() });
      await refreshPendingCount();
      return true;
    } catch (error: unknown) {
      if (!captureValidation(error, reviewErrors)) {
        reviewErrorMessage.value = getErrorMessage(error, 'Gagal menolak pengajuan.');
      }
      return false;
    } finally {
      isReviewing.value = false;
      reviewingId.value = null;
    }
  };

  // ==========================================
  // PENGATURAN AMBANG
  // ==========================================
  const fetchSettings = async (): Promise<void> => {
    isLoadingSettings.value = true;
    clearSettingsErrors();

    try {
      const response = await approvalApi.getSettings();
      settings.value = response.data.data;
    } catch (error: unknown) {
      settingsErrorMessage.value = getErrorMessage(
        error,
        'Gagal memuat pengaturan inventory.',
      );
    } finally {
      isLoadingSettings.value = false;
    }
  };

  const updateSettings = async (thresholdPercent: number): Promise<boolean> => {
    isSavingSettings.value = true;
    clearSettingsErrors();

    try {
      const response = await approvalApi.updateSettings({
        cost_variance_threshold_percent: thresholdPercent,
      });
      settings.value = response.data.data;
      return true;
    } catch (error: unknown) {
      if (!captureValidation(error, settingsErrors)) {
        settingsErrorMessage.value = getErrorMessage(
          error,
          'Gagal menyimpan pengaturan inventory.',
        );
      }
      return false;
    } finally {
      isSavingSettings.value = false;
    }
  };

  return {
    // State
    requests,
    settings,
    pendingCount,
    pagination,
    isLoading,
    isLoadingSettings,
    isSavingSettings,
    isReviewing,
    reviewingId,
    errorMessage,
    settingsErrorMessage,
    reviewErrorMessage,
    validationErrors,
    settingsErrors,
    reviewErrors,
    // Actions
    fetchRequests,
    refreshPendingCount,
    approveRequest,
    rejectRequest,
    fetchSettings,
    updateSettings,
    clearErrors,
    clearReviewErrors,
    clearSettingsErrors,
  };
});
