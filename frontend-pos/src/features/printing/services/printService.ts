import { isApiError } from '@shared/utils/getErrorMessage';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type {
  CreatePrintJobPayload,
  PrintJob,
  PrintJobActionPayload,
  PrintJobStatus,
} from '@shared/types/printing';
import { printingApi } from '../api/printingApi';
import { usePrintingStore } from '../stores/printingStore';
import { usePrintSettingsStore } from '../stores/printSettingsStore';
import { printPreviewInBrowser } from '../utils/printPreview';
import { printViaWebUsb } from '../utils/webUsbPrint';

const DOCUMENT_LABELS: Record<string, string> = {
  receipt: 'struk',
  kot: 'KOT',
  proforma: 'bill sementara',
  void: 'void',
  shift_report: 'Z-Report',
  open_drawer: 'buka laci',
  test_print: 'test print',
};

const docLabel = (type: string): string => DOCUMENT_LABELS[type] ?? type;

const apiErrorMessage = (error: unknown, fallback: string): string => {
  if (isApiError(error)) {
    const data = error.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined;
    const firstValidation = Object.values(data?.errors ?? {})[0]?.[0];
    if (firstValidation) return firstValidation;
    if (data?.message) return data.message;
  }
  return error instanceof Error && error.message ? error.message : fallback;
};

const decodeBase64 = (base64: string): ArrayBuffer => {
  const binary = globalThis.atob(base64);
  const buffer = new ArrayBuffer(binary.length);
  const bytes = new Uint8Array(buffer);
  for (let index = 0; index < binary.length; index += 1) {
    bytes[index] = binary.charCodeAt(index);
  }
  return buffer;
};

const recordPrinted = async (job: PrintJob, store: ReturnType<typeof usePrintingStore>): Promise<void> => {
  store.updateRecentJob({ ...job, status: 'printed' });
  try {
    const response = await printingApi.reportResult(job.id, { status: 'printed' });
    store.updateRecentJob({ ...response.data.data, content_base64: job.content_base64 });
  } catch {
    // Local bridge already printed; backend can reconcile from job history.
  }
};

const recordFailed = async (
  job: PrintJob,
  errorCode: string,
  errorMessage: string,
  store: ReturnType<typeof usePrintingStore>,
): Promise<void> => {
  const failureId = `job-${job.id}`;
  store.updateRecentJob({ ...job, status: 'failed', error_code: errorCode, error_message: errorMessage });
  store.addFailure({
    id: failureId,
    title: `Gagal mencetak ${docLabel(job.document_type)}`,
    message: errorMessage,
    errorCode,
    job,
  });

  try {
    const response = await printingApi.reportResult(job.id, {
      status: 'failed',
      error_code: errorCode.slice(0, 64),
      error_message: errorMessage.slice(0, 255),
    });
    store.updateRecentJob({ ...response.data.data, content_base64: job.content_base64 });
  } catch {
    // Keep the local failure toast as source of truth for retry.
  }
};

const microtask = (callback: () => Promise<void>): void => {
  void Promise.resolve().then(callback);
};

export const usePrintService = () => {
  const store = usePrintingStore();
  const settings = usePrintSettingsStore();

  const reportCreationFailure = (documentType: string, error: unknown): void => {
    store.addFailure({
      title: `Gagal menyiapkan ${docLabel(documentType)}`,
      message: apiErrorMessage(error, 'Print job gagal dibuat di server.'),
      errorCode: isApiError(error) ? String(error.response?.status ?? 'create_failed') : 'create_failed',
      job: null,
    });
  };

  const checkBridge = async (): Promise<boolean> => {
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), 3000);
    try {
      const response = await fetch(`${settings.normalizedBridgeUrl()}/health`, {
        method: 'GET',
        signal: controller.signal,
      });
      const ok = response.ok;
      store.setBridgeStatus(ok ? 'online' : 'offline');
      return ok;
    } catch {
      store.setBridgeStatus('offline');
      return false;
    } finally {
      window.clearTimeout(timer);
    }
  };

  const dispatchJob = async (job: PrintJob): Promise<void> => {
    store.removeFailureForJob(job.id);

    if (!job.content_base64) {
      await recordFailed(job, 'missing_content', 'Konten ESC/POS tidak tersedia pada print job.', store);
      return;
    }

    if (!settings.enabled) {
      if (settings.browserFallback && job.preview) {
        await fallbackJob(job);
        return;
      }
      await recordFailed(
        job,
        'bridge_disabled',
        'Print bridge dinonaktifkan di pengaturan lokal POS.',
        store,
      );
      return;
    }

    const printer = job.printer;
    if (!printer) {
      if (settings.browserFallback && job.preview) {
        await fallbackJob(job);
        return;
      }
      await recordFailed(
        job,
        'printer_not_configured',
        'Job tidak memiliki printer tujuan. Atur routing stasiun di Back Office.',
        store,
      );
      return;
    }

    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), 8000);
    try {
      const headers: Record<string, string> = {
        'Content-Type': 'application/octet-stream',
        'X-Job-Id': `sr-${job.id}-${job.content_sha256.slice(0, 12)}`,
        'X-Printer-Connection': printer.connection_type,
      };
      if (settings.bridgeToken.trim()) {
        headers['X-Bridge-Token'] = settings.bridgeToken.trim();
      }
      if (printer.connection_type === 'network') {
        if (printer.host) headers['X-Printer-Host'] = printer.host;
        headers['X-Printer-Port'] = String(printer.port ?? 9100);
      } else if (printer.usb_path) {
        headers['X-Printer-Usb-Path'] = printer.usb_path;
      }

      const response = await fetch(`${settings.normalizedBridgeUrl()}/print`, {
        method: 'POST',
        headers,
        body: decodeBase64(job.content_base64),
        signal: controller.signal,
      });

      if (!response.ok) {
        let code = `bridge_http_${response.status}`;
        let message = `Print bridge menolak job (HTTP ${response.status}).`;
        try {
          const payload = (await response.json()) as { code?: string; message?: string };
          if (payload.code) code = payload.code;
          if (payload.message) message = payload.message;
        } catch {
          // Keep generic HTTP error.
        }
        if (response.status === 401 || response.status === 403) {
          message = 'Token print bridge tidak valid atau origin POS tidak diizinkan.';
        }
        store.setBridgeStatus('online');
        await recordFailed(job, code, message, store);
        return;
      }

      store.setBridgeStatus('online');
      await recordPrinted(job, store);
    } catch (error: unknown) {
      const aborted = error instanceof DOMException && error.name === 'AbortError';
      store.setBridgeStatus('offline');
      await recordFailed(
        job,
        aborted ? 'bridge_timeout' : 'bridge_unreachable',
        aborted
          ? 'Print bridge tidak merespons dalam 8 detik.'
          : 'Print bridge lokal tidak dapat dihubungi. Pastikan service berjalan di komputer kasir.',
        store,
      );
    } finally {
      window.clearTimeout(timer);
    }
  };

  const retryJob = async (job: PrintJob): Promise<void> => {
    await dispatchJob(job);
  };

  const fallbackJob = async (job: PrintJob): Promise<void> => {
    store.removeFailureForJob(job.id);

    if (job.printer?.connection_type === 'usb' && job.content_base64) {
      const printed = await printViaWebUsb(decodeBase64(job.content_base64));
      if (printed) {
        await recordPrinted(job, store);
        return;
      }
    }

    if (!job.preview) {
      await recordFailed(job, 'preview_unavailable', 'Preview dokumen tidak tersedia untuk fallback browser.', store);
      return;
    }

    printPreviewInBrowser(job.preview);
    await recordPrinted(job, store);
  };

  const printDocument = async (payload: CreatePrintJobPayload): Promise<PrintJob[]> => {
    try {
      const response = await printingApi.createJob(payload, newIdempotencyKey());
      const jobs = response.data.data;
      for (const job of jobs) {
        store.addRecentJob(job);
        microtask(() => dispatchJob(job));
      }
      return jobs;
    } catch (error: unknown) {
      reportCreationFailure(payload.document_type, error);
      return [];
    }
  };

  const reprintJob = async (id: number, payload: PrintJobActionPayload): Promise<PrintJob | null> => {
    try {
      const job = (await printingApi.reprint(id, payload)).data.data;
      store.addRecentJob(job);
      microtask(() => dispatchJob(job));
      return job;
    } catch (error: unknown) {
      reportCreationFailure('reprint', error);
      return null;
    }
  };

  const openDrawerForJob = async (id: number, payload: PrintJobActionPayload): Promise<PrintJob | null> => {
    try {
      const job = (await printingApi.openDrawerForJob(id, payload)).data.data;
      store.addRecentJob(job);
      microtask(() => dispatchJob(job));
      return job;
    } catch (error: unknown) {
      reportCreationFailure('open_drawer', error);
      return null;
    }
  };

  const openDrawer = async (payload: PrintJobActionPayload): Promise<PrintJob | null> => {
    try {
      const job = (await printingApi.openDrawer(payload)).data.data;
      store.addRecentJob(job);
      microtask(() => dispatchJob(job));
      return job;
    } catch (error: unknown) {
      reportCreationFailure('open_drawer', error);
      return null;
    }
  };

  const updateLocalStatus = (jobId: number, status: PrintJobStatus): void => {
    const current = store.recentJobs.find((item) => item.id === jobId);
    if (current) store.updateRecentJob({ ...current, status });
  };

  return {
    dispatchJob,
    retryJob,
    fallbackJob,
    printDocument,
    reprintJob,
    openDrawerForJob,
    openDrawer,
    checkBridge,
    updateLocalStatus,
  };
};
