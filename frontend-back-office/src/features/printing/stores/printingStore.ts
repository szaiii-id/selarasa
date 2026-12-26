import { defineStore } from 'pinia';
import { ref } from 'vue';
import { printingApi } from '../api/printingApi';
import { getErrorMessage, isApiError } from '@shared/utils/getErrorMessage';
import { isOutletInactiveMessage } from '@/features/settings/outlet/utils/outletInactive';
import type {
  OutletPrinter,
  OutletPrinterPayload,
  PrintJob,
  PrintJobActionPayload,
  PrintJobListMeta,
  PrintStationRoute,
  PrintStationRoutePayload,
} from '@shared/types/printing';

export const PRINT_INACTIVE_MESSAGE = 'Outlet nonaktif. Data printer hanya dapat dibaca.';

export const usePrintingStore = defineStore('printing', () => {
  const printers = ref<OutletPrinter[]>([]);
  const routes = ref<PrintStationRoute[]>([]);
  const jobs = ref<PrintJob[]>([]);
  const jobMeta = ref<PrintJobListMeta>({
    current_page: 1,
    last_page: 1,
    per_page: 20,
    total: 0,
  });
  const selectedJob = ref<PrintJob | null>(null);

  const isLoading = ref(false);
  const isSaving = ref(false);
  const errorMessage = ref<string | null>(null);
  const errorStatus = ref<number | null>(null);
  const validationErrors = ref<Record<string, string[]>>({});

  const resetFeedback = (): void => {
    errorMessage.value = null;
    errorStatus.value = null;
    validationErrors.value = {};
  };

  const handleError = (error: unknown, fallback: string): void => {
    validationErrors.value = {};
    errorStatus.value = null;

    if (isApiError(error)) {
      const status = error.response?.status ?? null;
      const data = error.response?.data as
        | { message?: string; errors?: Record<string, string[]>; code?: string }
        | undefined;
      errorStatus.value = status;

      if (status === 422 && data?.errors) {
        validationErrors.value = data.errors;
        errorMessage.value = data.message ?? fallback;
        return;
      }

      if (status === 409 && isOutletInactiveMessage(data?.message ?? data?.code)) {
        errorMessage.value = PRINT_INACTIVE_MESSAGE;
        return;
      }

      errorMessage.value = data?.message ?? fallback;
      return;
    }

    errorMessage.value = getErrorMessage(error, fallback);
  };

  const loadPrinters = async (): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();
    try {
      printers.value = (await printingApi.listPrinters()).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat daftar printer.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const createPrinter = async (payload: OutletPrinterPayload): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await printingApi.createPrinter(payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menambah printer.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const updatePrinter = async (
    id: number,
    payload: OutletPrinterPayload & { expected_version: number },
  ): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await printingApi.updatePrinter(id, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memperbarui printer.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const deletePrinter = async (printer: OutletPrinter): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await printingApi.deletePrinter(printer.id, printer.version);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menghapus printer.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const testPrint = async (id: number): Promise<PrintJob | null> => {
    isSaving.value = true;
    resetFeedback();
    try {
      return (await printingApi.testPrint(id)).data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membuat test print.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const loadRoutes = async (): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();
    try {
      routes.value = (await printingApi.listRoutes()).data.data;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat routing stasiun.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const createRoute = async (payload: PrintStationRoutePayload): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await printingApi.createRoute(payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menambah routing stasiun.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const updateRoute = async (
    id: number,
    payload: PrintStationRoutePayload & { expected_version: number },
  ): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await printingApi.updateRoute(id, payload);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memperbarui routing stasiun.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const deleteRoute = async (route: PrintStationRoute): Promise<boolean> => {
    isSaving.value = true;
    resetFeedback();
    try {
      await printingApi.deleteRoute(route.id, route.version);
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal menghapus routing stasiun.');
      return false;
    } finally {
      isSaving.value = false;
    }
  };

  const loadJobs = async (params: Record<string, unknown> = {}): Promise<boolean> => {
    isLoading.value = true;
    resetFeedback();
    try {
      const response = await printingApi.listJobs(params);
      jobs.value = response.data.data;
      jobMeta.value = response.data.meta;
      return true;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat riwayat cetak.');
      return false;
    } finally {
      isLoading.value = false;
    }
  };

  const loadJob = async (id: number): Promise<PrintJob | null> => {
    resetFeedback();
    try {
      const job = (await printingApi.showJob(id)).data.data;
      selectedJob.value = job;
      return job;
    } catch (error: unknown) {
      handleError(error, 'Gagal memuat detail antrean cetak.');
      return null;
    }
  };

  const reprint = async (id: number, payload: PrintJobActionPayload): Promise<PrintJob | null> => {
    isSaving.value = true;
    resetFeedback();
    try {
      return (await printingApi.reprint(id, payload)).data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membuat cetak ulang.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  const openDrawer = async (id: number, payload: PrintJobActionPayload): Promise<PrintJob | null> => {
    isSaving.value = true;
    resetFeedback();
    try {
      return (await printingApi.openDrawer(id, payload)).data.data;
    } catch (error: unknown) {
      handleError(error, 'Gagal membuat perintah buka laci.');
      return null;
    } finally {
      isSaving.value = false;
    }
  };

  return {
    printers,
    routes,
    jobs,
    jobMeta,
    selectedJob,
    isLoading,
    isSaving,
    errorMessage,
    errorStatus,
    validationErrors,
    resetFeedback,
    loadPrinters,
    createPrinter,
    updatePrinter,
    deletePrinter,
    testPrint,
    loadRoutes,
    createRoute,
    updateRoute,
    deleteRoute,
    loadJobs,
    loadJob,
    reprint,
    openDrawer,
  };
});
