import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { inventoryReportApi } from '../../api/inventoryReportApi';
import { useInventoryReportStore } from '../inventoryReportStore';
import {
  EXPORT_LIMIT_MESSAGE,
  EXPORT_THROTTLED_MESSAGE,
} from '../../utils/csvDownload';

vi.mock('../../api/inventoryReportApi', () => ({
  inventoryReportApi: {
    summary: vi.fn(),
    adjustments: vi.fn(),
    waste: vi.fn(),
    stockCard: vi.fn(),
    exportCsv: vi.fn(),
  },
}));

const period = {
  preset: 'today' as const,
  timezone: 'Asia/Makassar',
  date_from: '2026-12-24',
  date_to: '2026-12-24',
  previous_date_from: '2026-12-23',
  previous_date_to: '2026-12-23',
  granularity: 'day' as const,
};

const meta = { current_page: 1, last_page: 1, per_page: 15, total: 0 };

const summaryResponse = {
  period,
  totals: {
    material_count: 0,
    movement_count: 0,
    opening_qty: '0.0000',
    inbound_qty: '0.0000',
    sale_out_qty: '0.0000',
    waste_out_qty: '0.0000',
    manual_out_qty: '0.0000',
    adjustment_qty: '0.0000',
    reversal_qty: '0.0000',
    net_change_qty: '0.0000',
    closing_qty: '0.0000',
  },
  data: [],
  meta,
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();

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
  vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
});

describe('useInventoryReportStore', () => {
  it('loads the four inventory reports into their own state', async () => {
    vi.mocked(inventoryReportApi.summary).mockResolvedValue({ data: summaryResponse } as never);
    vi.mocked(inventoryReportApi.adjustments).mockResolvedValue({
      data: { period, totals: { adjustment_count: 1 }, data: [], meta },
    } as never);
    vi.mocked(inventoryReportApi.waste).mockResolvedValue({
      data: { period, kpis: { waste_count: 1 }, data: [], meta },
    } as never);
    vi.mocked(inventoryReportApi.stockCard).mockResolvedValue({
      data: { period, material: { raw_material_id: 7, sku: 'RM-7', name: 'Beras' }, data: [], meta },
    } as never);

    const store = useInventoryReportStore();

    expect(await store.loadSummary({ preset: 'today' })).toBe(true);
    expect(await store.loadAdjustments({ preset: 'today' })).toBe(true);
    expect(await store.loadWaste({ preset: 'today' })).toBe(true);
    expect(await store.loadStockCard({ preset: 'today', raw_material_id: 7 })).toBe(true);

    expect(store.summary?.totals.material_count).toBe(0);
    expect(store.adjustments?.totals.adjustment_count).toBe(1);
    expect(store.waste?.kpis.waste_count).toBe(1);
    expect(store.stockCard?.material.raw_material_id).toBe(7);
    expect(store.isLoading).toBe(false);
  });

  it('maps 409 outlet_inactive to a clean read-only audit error', async () => {
    vi.mocked(inventoryReportApi.summary).mockRejectedValue({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });

    const store = useInventoryReportStore();

    expect(await store.loadSummary()).toBe(false);
    expect(store.errorMessage).toContain('Outlet aktif sedang nonaktif');
  });

  it('downloads CSV with the server filename from Content-Disposition', async () => {
    vi.mocked(inventoryReportApi.exportCsv).mockResolvedValue({
      data: new Blob(['a,b'], { type: 'text/csv' }),
      headers: {
        'content-disposition':
          "attachment; filename*=UTF-8''laporan-inventory-summary-OUTLET-01-2026-12-24_2026-12-25.csv",
      },
    } as never);

    let downloadedName = '';
    const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      downloadedName = this.download;
    });

    const store = useInventoryReportStore();

    expect(await store.exportCsv('summary', { preset: 'today' })).toBe(true);
    expect(downloadedName).toBe(
      'laporan-inventory-summary-OUTLET-01-2026-12-24_2026-12-25.csv',
    );
    expect(clickSpy).toHaveBeenCalledTimes(1);
    expect(store.isExporting).toBe(false);
  });

  it('falls back to a safe filename when Content-Disposition is absent', async () => {
    vi.mocked(inventoryReportApi.exportCsv).mockResolvedValue({
      data: new Blob(['a,b'], { type: 'text/csv' }),
      headers: {},
    } as never);

    let downloadedName = '';
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      downloadedName = this.download;
    });

    const store = useInventoryReportStore();
    await store.exportCsv('stock-card', { raw_material_id: 7 });

    expect(downloadedName).toBe('laporan-inventory-stock-card.csv');
  });

  it('surfaces 422 export_limit_exceeded and 429 throttle messages', async () => {
    vi.mocked(inventoryReportApi.exportCsv).mockRejectedValueOnce({
      response: {
        status: 422,
        data: new Blob([JSON.stringify({ code: 'export_limit_exceeded' })], {
          type: 'application/json',
        }),
      },
    });

    const store = useInventoryReportStore();

    expect(await store.exportCsv('summary')).toBe(false);
    expect(store.errorMessage).toBe(EXPORT_LIMIT_MESSAGE);

    vi.mocked(inventoryReportApi.exportCsv).mockRejectedValueOnce({
      response: { status: 429 },
    });

    expect(await store.exportCsv('summary')).toBe(false);
    expect(store.errorMessage).toBe(EXPORT_THROTTLED_MESSAGE);
  });
});
