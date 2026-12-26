import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { printingApi } from '../../api/printingApi';
import { usePrintService } from '../printService';
import { usePrintingStore } from '../../stores/printingStore';
import { usePrintSettingsStore } from '../../stores/printSettingsStore';
import { printPreviewInBrowser } from '../../utils/printPreview';
import type { PrintJob } from '@shared/types/printing';

vi.mock('../../api/printingApi', () => ({
  printingApi: {
    getConfig: vi.fn(),
    createJob: vi.fn(),
    reportResult: vi.fn(),
    reprint: vi.fn(),
    openDrawerForJob: vi.fn(),
    openDrawer: vi.fn(),
  },
}));

vi.mock('../../utils/printPreview', () => ({
  printPreviewInBrowser: vi.fn(),
}));

const preview = {
  type: 'receipt' as const,
  chars_per_line: 32,
  title: 'STRUK PEMBAYARAN',
  subtitle: [],
  header: [],
  meta: [],
  items: [],
  rows: [],
  payments: [],
  notes: [],
  footer: [],
  is_reprint: false,
  copy_number: 1,
  reprint_reason: null,
  open_drawer: true,
};

const makeJob = (overrides: Partial<PrintJob> = {}): PrintJob => ({
  id: 5,
  batch_id: 'batch-1',
  outlet_id: 1,
  printer_id: 1,
  printer_name: 'Kasir',
  printer: {
    id: 1,
    name: 'Kasir',
    connection_type: 'network',
    host: '192.168.1.50',
    port: 9100,
    usb_path: null,
    chars_per_line: 32,
    supports_cash_drawer: true,
    is_active: true,
  },
  station_key: 'cashier',
  station_name: 'Kasir',
  document_type: 'receipt',
  reference_type: 'order',
  reference_id: 9,
  reference_number: 'ORD-1',
  source_job_id: null,
  is_reprint: false,
  copy_number: 1,
  reprint_reason: null,
  requested_by: 'u1',
  approved_by: null,
  status: 'pending',
  chars_per_line: 32,
  preview,
  content_base64: 'G0A=',
  content_sha256: 'abcdef1234567890',
  byte_length: 2,
  attempts: 0,
  error_code: null,
  error_message: null,
  printed_at: null,
  created_at: null,
  updated_at: null,
  ...overrides,
});

let fetchMock: ReturnType<typeof vi.fn>;

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
  vi.useFakeTimers({ shouldAdvanceTime: true });
  fetchMock = vi.fn();
  vi.stubGlobal('fetch', fetchMock);
  const settings = usePrintSettingsStore();
  settings.bridgeToken = 'secret-token';
  vi.mocked(printingApi.reportResult).mockImplementation(async (_id, payload) => ({
    data: {
      data: makeJob({
        status: payload.status,
        error_code: payload.error_code ?? null,
        error_message: payload.error_message ?? null,
      }),
    },
  }) as never);
});

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

describe('POS printService', () => {
  it('creates backend jobs then sends ESC/POS bytes to the local bridge and reports printed', async () => {
    const job = makeJob();
    vi.mocked(printingApi.createJob).mockResolvedValue({ data: { data: [job] } } as never);
    fetchMock.mockResolvedValue({ ok: true, status: 200, json: async () => ({ ok: true }) });
    const service = usePrintService();
    const store = usePrintingStore();

    const jobs = await service.printDocument({ document_type: 'receipt', order_id: 9 });

    expect(jobs).toHaveLength(1);
    expect(printingApi.createJob).toHaveBeenCalledWith(
      { document_type: 'receipt', order_id: 9 },
      expect.any(String),
    );
    await vi.waitFor(() => expect(printingApi.reportResult).toHaveBeenCalledWith(5, { status: 'printed' }));
    expect(fetchMock).toHaveBeenCalledWith(
      'http://127.0.0.1:9199/print',
      expect.objectContaining({
        method: 'POST',
        headers: expect.objectContaining({
          'X-Bridge-Token': 'secret-token',
          'X-Job-Id': 'sr-5-abcdef123456',
          'X-Printer-Connection': 'network',
          'X-Printer-Host': '192.168.1.50',
          'X-Printer-Port': '9100',
        }),
      }),
    );
    const request = fetchMock.mock.calls[0]?.[1] as { body: ArrayBuffer };
    expect(request.body.byteLength).toBe(2);
    expect(store.failures).toHaveLength(0);
    expect(store.bridgeStatus).toBe('online');
    expect(store.recentJobs[0]?.status).toBe('printed');
  });

  it('records failed result and shows retry toast when bridge is unreachable', async () => {
    const job = makeJob();
    vi.mocked(printingApi.createJob).mockResolvedValue({ data: { data: [job] } } as never);
    fetchMock.mockRejectedValue(new TypeError('fetch failed'));
    const service = usePrintService();
    const store = usePrintingStore();

    await service.printDocument({ document_type: 'receipt', order_id: 9 });

    await vi.waitFor(() => expect(store.failures).toHaveLength(1));
    expect(printingApi.reportResult).toHaveBeenCalledWith(5, {
      status: 'failed',
      error_code: 'bridge_unreachable',
      error_message: expect.any(String),
    });
    expect(store.failures[0]?.title).toContain('struk');
    expect(store.bridgeStatus).toBe('offline');

    fetchMock.mockResolvedValue({ ok: true, status: 200, json: async () => ({ ok: true }) });
    await service.retryJob(job);
    await vi.waitFor(() => expect(store.failures).toHaveLength(0));
    expect(store.recentJobs[0]?.status).toBe('printed');
  });

  it('supports browser fallback with preview and reports printed', async () => {
    const job = makeJob({ content_base64: undefined });
    const service = usePrintService();
    const store = usePrintingStore();
    store.recentJobs = [job];

    await service.fallbackJob(job);

    expect(printPreviewInBrowser).toHaveBeenCalledWith(preview);
    expect(printingApi.reportResult).toHaveBeenCalledWith(5, { status: 'printed' });
  });

  it('adds a failure toast when backend job creation fails', async () => {
    vi.mocked(printingApi.createJob).mockRejectedValue({
      response: { status: 422, data: { message: 'The selected document type is invalid.' } },
    });
    const service = usePrintService();
    const store = usePrintingStore();

    const jobs = await service.printDocument({ document_type: 'kot', open_bill_id: 2 });

    expect(jobs).toEqual([]);
    expect(store.failures).toHaveLength(1);
    expect(store.failures[0]?.message).toContain('invalid');
  });
});
