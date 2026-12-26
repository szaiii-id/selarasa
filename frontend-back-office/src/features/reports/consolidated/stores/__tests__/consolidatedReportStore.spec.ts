import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { consolidatedReportApi } from '../../api/consolidatedReportApi';
import { useConsolidatedReportStore } from '../consolidatedReportStore';
import type {
  ConsolidatedInventoryResponse,
  ConsolidatedSalesResponse,
} from '../../types/consolidated';

vi.mock('../../api/consolidatedReportApi', () => ({
  consolidatedReportApi: {
    sales: vi.fn(),
    inventory: vi.fn(),
    exportCsv: vi.fn(),
  },
}));

const period = {
  preset: 'today' as const,
  tz_mode: 'outlet_local' as const,
  reference_timezone: null,
  date_from: '2026-12-26',
  date_to: '2026-12-26',
  granularity: 'hour' as const,
  days: 1,
};

const meta = {
  outlets: [],
  total_outlets: 1,
  include_inactive: false,
  tz_mode: 'outlet_local' as const,
  reference_timezone: null,
};

const salesResponse = {
  period,
  meta,
  data: {
    summary: { completed_order_count: 2, grand_total: '150000.00' },
    by_outlet: [],
    trend: [],
  },
} as unknown as ConsolidatedSalesResponse;

const inventoryResponse = {
  period,
  meta,
  data: {
    summary: { outlet_count: 2, inventory_qty: '10.0000' },
    by_outlet: [],
    active_transfers: [],
  },
} as unknown as ConsolidatedInventoryResponse;

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useConsolidatedReportStore', () => {
  it('loads consolidated sales and inventory reports', async () => {
    vi.mocked(consolidatedReportApi.sales).mockResolvedValue({ data: salesResponse } as never);
    vi.mocked(consolidatedReportApi.inventory).mockResolvedValue({
      data: inventoryResponse,
    } as never);

    const store = useConsolidatedReportStore();

    expect(await store.loadSales({ tz_mode: 'reference_tz', reference_timezone: 'Asia/Jakarta' })).toBe(true);
    expect(store.sales?.data.summary.grand_total).toBe('150000.00');
    expect(consolidatedReportApi.sales).toHaveBeenCalledWith({
      tz_mode: 'reference_tz',
      reference_timezone: 'Asia/Jakarta',
    });

    expect(await store.loadInventory({ outlet_ids: [1, 2], include_inactive: true })).toBe(true);
    expect(store.inventory?.data.summary.outlet_count).toBe(2);
    expect(store.isLoading).toBe(false);
  });

  it('maps failed loads and CSV exports to errors', async () => {
    vi.mocked(consolidatedReportApi.sales).mockRejectedValue({
      response: { status: 403, data: { message: 'Forbidden.' } },
    });
    vi.mocked(consolidatedReportApi.exportCsv).mockRejectedValue({
      response: {
        status: 422,
        data: new Blob([JSON.stringify({ code: 'export_limit_exceeded' })], { type: 'application/json' }),
      },
    });

    const store = useConsolidatedReportStore();

    expect(await store.loadSales()).toBe(false);
    expect(store.errorMessage).toBe('Forbidden.');
    expect(await store.exportCsv('inventory')).toBe(false);
    expect(store.errorMessage).toContain('10.000');
    expect(store.isExporting).toBe(false);
  });

  it('downloads the CSV using the server filename', async () => {
    Object.defineProperty(URL, 'createObjectURL', {
      writable: true,
      configurable: true,
      value: vi.fn(() => 'blob:mock'),
    });
    Object.defineProperty(URL, 'revokeObjectURL', {
      writable: true,
      configurable: true,
      value: vi.fn(),
    });
    vi.mocked(consolidatedReportApi.exportCsv).mockResolvedValue({
      data: new Blob(['a,b'], { type: 'text/csv' }),
      headers: {
        'content-disposition':
          'attachment; filename="laporan-konsolidasi-stok-2026-12-26_2026-12-26.csv"',
      },
    } as never);

    let downloadedName = '';
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      downloadedName = this.download;
    });

    const store = useConsolidatedReportStore();

    expect(await store.exportCsv('inventory', { outlet_ids: [1, 2] })).toBe(true);
    expect(downloadedName).toBe('laporan-konsolidasi-stok-2026-12-26_2026-12-26.csv');
  });
});
