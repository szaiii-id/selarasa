import { defineStore } from 'pinia';
import { ref } from 'vue';
import { selfOrderApi } from '../api/selfOrderApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  GeneratedQr,
  SelfOrderHistoryFilters,
  SelfOrderHistoryItem,
  SelfOrderHistoryMeta,
  SelfOrderQrTable,
  SelfOrderSalesChannelOption,
  SelfOrderSetting,
  SelfOrderSettingPayload,
} from '../types/selfOrder';

interface ApiErrorPayload {
  message?: string;
  code?: string;
  errors?: Record<string, string[]>;
}

const EMPTY_META: SelfOrderHistoryMeta = {
  current_page: 1,
  last_page: 1,
  per_page: 15,
  total: 0,
};

function errorCode(error: unknown): string | null {
  if (!isApiError(error)) return null;
  const data = error.response?.data as ApiErrorPayload | undefined;
  return data?.code ?? null;
}

function friendlyMessage(error: unknown, fallback: string): string {
  const code = errorCode(error);
  if (code === 'outlet_inactive') return 'Outlet nonaktif. Data hanya dapat dibaca.';
  if (code === 'version_conflict') return 'Pengaturan sudah berubah. Muat ulang halaman lalu coba lagi.';
  if (code === 'self_order_public_url_missing' || code === 'self_order_public_url_insecure') {
    return 'URL publik Self Order belum dikonfigurasi dengan benar.';
  }
  return getErrorMessage(error, fallback);
}

export const useSelfOrderStore = defineStore('selfOrder', () => {
  const tables = ref<SelfOrderQrTable[]>([]);
  const setting = ref<SelfOrderSetting | null>(null);
  const channels = ref<SelfOrderSalesChannelOption[]>([]);
  const requests = ref<SelfOrderHistoryItem[]>([]);
  const meta = ref<SelfOrderHistoryMeta>({ ...EMPTY_META });
  const errors = ref<Record<string, string[]>>({});

  const loadingTables = ref(false);
  const loadingSettings = ref(false);
  const loadingRequests = ref(false);
  const savingSettings = ref(false);
  const actingTableId = ref<number | null>(null);

  const errorMessage = ref<string | null>(null);
  const notice = ref<string | null>(null);

  const clearFeedback = (): void => {
    errorMessage.value = null;
    errors.value = {};
    notice.value = null;
  };

  const captureError = (error: unknown, fallback: string): void => {
    if (isApiError(error) && error.response?.status === 422) {
      const data = error.response.data as ApiErrorPayload | undefined;
      errors.value = data?.errors ?? {};
    } else {
      errors.value = {};
    }
    errorMessage.value = friendlyMessage(error, fallback);
  };

  const loadTables = async (): Promise<void> => {
    loadingTables.value = true;
    try {
      const response = await selfOrderApi.listTables();
      tables.value = response.data.data;
    } catch (error: unknown) {
      captureError(error, 'Gagal memuat daftar meja dan QR.');
    } finally {
      loadingTables.value = false;
    }
  };

  const generateQr = async (tableId: number): Promise<GeneratedQr | null> => {
    actingTableId.value = tableId;
    clearFeedback();

    try {
      const response = await selfOrderApi.generateQr(tableId);
      notice.value = 'QR baru berhasil dibuat. Token hanya ditampilkan sekali.';
      await loadTables();
      return response.data.data;
    } catch (error: unknown) {
      captureError(error, 'Gagal membuat QR meja.');
      return null;
    } finally {
      actingTableId.value = null;
    }
  };

  const revokeQr = async (tableId: number, reason = 'Dinonaktifkan dari Back Office'): Promise<boolean> => {
    actingTableId.value = tableId;
    clearFeedback();

    try {
      await selfOrderApi.revokeQr(tableId, reason);
      notice.value = 'QR meja dinonaktifkan. QR lama langsung tidak berlaku.';
      await loadTables();
      return true;
    } catch (error: unknown) {
      captureError(error, 'Gagal menonaktifkan QR meja.');
      return false;
    } finally {
      actingTableId.value = null;
    }
  };

  const loadSettings = async (): Promise<void> => {
    loadingSettings.value = true;
    clearFeedback();

    try {
      const [settingResponse, channelsResponse] = await Promise.all([
        selfOrderApi.getSettings(),
        selfOrderApi.listSalesChannels(),
      ]);
      setting.value = settingResponse.data.data;
      channels.value = Array.isArray(channelsResponse.data.data) ? channelsResponse.data.data : [];
    } catch (error: unknown) {
      captureError(error, 'Gagal memuat pengaturan Self Order.');
    } finally {
      loadingSettings.value = false;
    }
  };

  const saveSettings = async (payload: SelfOrderSettingPayload): Promise<boolean> => {
    savingSettings.value = true;
    clearFeedback();

    try {
      const response = await selfOrderApi.updateSettings(payload);
      setting.value = response.data.data;
      notice.value = 'Pengaturan Self Order tersimpan.';
      return true;
    } catch (error: unknown) {
      captureError(error, 'Gagal menyimpan pengaturan Self Order.');
      return false;
    } finally {
      savingSettings.value = false;
    }
  };

  const loadRequests = async (filters: SelfOrderHistoryFilters = {}): Promise<void> => {
    loadingRequests.value = true;
    errorMessage.value = null;

    try {
      const response = await selfOrderApi.listRequests(filters);
      requests.value = response.data.data;
      meta.value = response.data.meta ?? { ...EMPTY_META };
    } catch (error: unknown) {
      captureError(error, 'Gagal memuat riwayat request Self Order.');
    } finally {
      loadingRequests.value = false;
    }
  };

  const reset = (): void => {
    tables.value = [];
    setting.value = null;
    channels.value = [];
    requests.value = [];
    meta.value = { ...EMPTY_META };
    errors.value = {};
    errorMessage.value = null;
    notice.value = null;
  };

  return {
    tables,
    setting,
    channels,
    requests,
    meta,
    errors,
    loadingTables,
    loadingSettings,
    loadingRequests,
    savingSettings,
    actingTableId,
    errorMessage,
    notice,
    loadTables,
    generateQr,
    revokeQr,
    loadSettings,
    saveSettings,
    loadRequests,
    clearFeedback,
    reset,
  };
});
