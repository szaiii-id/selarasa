import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { printingApi } from '../../api/printingApi';
import { PRINT_INACTIVE_MESSAGE, usePrintingStore } from '../printingStore';

vi.mock('../../api/printingApi', () => ({
  printingApi: {
    listPrinters: vi.fn(),
    createPrinter: vi.fn(),
    updatePrinter: vi.fn(),
    deletePrinter: vi.fn(),
    testPrint: vi.fn(),
    listRoutes: vi.fn(),
    createRoute: vi.fn(),
    updateRoute: vi.fn(),
    deleteRoute: vi.fn(),
    listJobs: vi.fn(),
    showJob: vi.fn(),
    reprint: vi.fn(),
    openDrawer: vi.fn(),
  },
}));

const printer = {
  id: 1,
  outlet_id: 1,
  name: 'Kasir',
  connection_type: 'network' as const,
  host: '192.168.1.50',
  port: 9100,
  usb_path: null,
  chars_per_line: 32 as const,
  supports_cash_drawer: true,
  is_active: true,
  version: 1,
  updated_by: null,
  created_at: null,
  updated_at: null,
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('BO printingStore', () => {
  it('loads printers and routes', async () => {
    vi.mocked(printingApi.listPrinters).mockResolvedValue({ data: { data: [printer] } } as never);
    vi.mocked(printingApi.listRoutes).mockResolvedValue({
      data: {
        data: [
          {
            id: 3,
            outlet_id: 1,
            station_key: 'cashier',
            name: 'Kasir',
            document_type: 'receipt',
            product_category_id: null,
            printer_id: 1,
            printer,
            product_category: null,
            is_active: true,
            version: 1,
            updated_by: null,
            created_at: null,
            updated_at: null,
          },
        ],
      },
    } as never);
    const store = usePrintingStore();

    await store.loadPrinters();
    await store.loadRoutes();

    expect(store.printers).toHaveLength(1);
    expect(store.routes[0]?.station_key).toBe('cashier');
  });

  it('maps 409 outlet_inactive to a read-only message', async () => {
    vi.mocked(printingApi.createPrinter).mockRejectedValue({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });
    const store = usePrintingStore();

    const ok = await store.createPrinter({
      name: 'Baru',
      connection_type: 'network',
      host: '192.168.1.60',
      port: 9100,
      chars_per_line: 32,
    });

    expect(ok).toBe(false);
    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe(PRINT_INACTIVE_MESSAGE);
  });

  it('keeps 422 validation errors field-by-field', async () => {
    vi.mocked(printingApi.updatePrinter).mockRejectedValue({
      response: {
        status: 422,
        data: { message: 'The given data was invalid.', errors: { host: ['Host wajib diisi.'] } },
      },
    });
    const store = usePrintingStore();

    const ok = await store.updatePrinter(1, {
      name: 'Kasir',
      connection_type: 'network',
      host: '',
      port: 9100,
      chars_per_line: 32,
      expected_version: 1,
    });

    expect(ok).toBe(false);
    expect(store.validationErrors.host).toEqual(['Host wajib diisi.']);
  });

  it('loads job page and creates reprint via API', async () => {
    const job = {
      id: 9,
      batch_id: 'batch',
      outlet_id: 1,
      printer_id: 1,
      printer_name: 'Kasir',
      station_key: 'cashier',
      station_name: 'Kasir',
      document_type: 'receipt',
      reference_type: 'order',
      reference_id: 10,
      reference_number: 'ORD-1',
      source_job_id: null,
      is_reprint: false,
      copy_number: 1,
      reprint_reason: null,
      requested_by: 'u1',
      approved_by: null,
      status: 'printed',
      chars_per_line: 32,
      preview: null,
      content_sha256: 'abc',
      byte_length: 100,
      attempts: 1,
      error_code: null,
      error_message: null,
      printed_at: null,
      created_at: null,
      updated_at: null,
    } as const;
    vi.mocked(printingApi.listJobs).mockResolvedValue({
      data: {
        data: [job],
        meta: { current_page: 1, last_page: 2, per_page: 20, total: 21 },
      },
    } as never);
    vi.mocked(printingApi.reprint).mockResolvedValue({
      data: { message: 'ok', data: { ...job, id: 10, is_reprint: true, copy_number: 2 } },
    } as never);
    const store = usePrintingStore();

    await store.loadJobs({ status: 'printed' });
    const copy = await store.reprint(9, { reason: 'struk rusak' });

    expect(store.jobs[0]?.id).toBe(9);
    expect(store.jobMeta.total).toBe(21);
    expect(printingApi.reprint).toHaveBeenCalledWith(9, { reason: 'struk rusak' });
    expect(copy?.copy_number).toBe(2);
  });
});
