import { defineStore } from 'pinia';
import { ref } from 'vue';
import { kdsApi } from '../api/kdsApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import type {
  KdsStation,
  KdsStationPayload,
  KdsStationRoute,
  KdsStationRoutePayload,
} from '@shared/types/kds';

export type KdsDeleteResult = 'ok' | 'in_use' | 'error';

export const KDS_INACTIVE_MESSAGE =
  'Outlet nonaktif. Pengaturan KDS hanya dapat dibaca.';

export const useKdsStore = defineStore('kdsSettings', () => {
  const stations = ref<KdsStation[]>([]);
  const routes = ref<KdsStationRoute[]>([]);
  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const resetFeedback = (): void => {
    errorMessage.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    validationErrors.value = {};

    if (isApiError(error)) {
      const data = error.response?.data as
        | { message?: string; errors?: Record<string, string[]>; code?: string }
        | undefined;
      const status = error.response?.status;

      if (status === 422 && data?.errors) {
        validationErrors.value = data.errors;
        errorMessage.value = data.message ?? fallback;
        return;
      }

      if (data?.code === 'outlet_inactive' || data?.message === 'outlet_inactive') {
        errorMessage.value = KDS_INACTIVE_MESSAGE;
        return;
      }

      errorMessage.value = data?.message ?? fallback;
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const loadStations = async (): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();
    try {
      stations.value = (await kdsApi.listStations()).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat stasiun KDS.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadRoutes = async (): Promise<boolean> => {
    resetFeedback();
    try {
      routes.value = (await kdsApi.listRoutes()).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat routing KDS.');
      return false;
    }
  };

  const createStation = async (payload: KdsStationPayload): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await kdsApi.createStation(payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menambah stasiun KDS.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const updateStation = async (
    id: number,
    payload: KdsStationPayload & { expected_version: number },
  ): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await kdsApi.updateStation(id, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memperbarui stasiun KDS.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const deleteStation = async (
    station: KdsStation,
    detachRoutes = false,
  ): Promise<KdsDeleteResult> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await kdsApi.deleteStation(station.id, {
        expected_version: station.version,
        ...(detachRoutes ? { detach_routes: true } : {}),
      });
      return 'ok';
    } catch (error: unknown) {
      if (isApiError(error)) {
        const data = error.response?.data as { code?: string; message?: string } | undefined;
        if (error.response?.status === 409 && data?.code === 'kds_station_in_use') {
          return 'in_use';
        }
      }
      handleError(error, 'Gagal menonaktifkan stasiun KDS.');
      return 'error';
    } finally {
      isSaving.value = false;
    }
  };

  const saveRoutes = async (nextRoutes: KdsStationRoutePayload[]): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      routes.value = (await kdsApi.replaceRoutes(nextRoutes)).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menyimpan routing KDS.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    stations,
    routes,
    isLoading,
    isSaving,
    errorMessage,
    validationErrors,
    resetFeedback,
    loadStations,
    loadRoutes,
    createStation,
    updateStation,
    deleteStation,
    saveRoutes,
  };
});
