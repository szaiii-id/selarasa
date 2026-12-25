import { beforeEach, describe, expect, it, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { reportApi } from '../../api/reportApi';
import { useReportStore } from '../reportStore';

vi.mock('../../api/reportApi', () => ({
  reportApi: {
    dashboard: vi.fn(),
    sales: vi.fn(),
    products: vi.fn(),
    shifts: vi.fn(),
    inventoryOverview: vi.fn(),
    exportCsv: vi.fn(),
  },
}));

const period = {
  preset: 'today' as const,
  timezone: 'Asia/Makassar',
  date_from: '2026-12-23',
  date_to: '2026-12-23',
  previous_date_from: '2026-12-22',
  previous_date_to: '2026-12-22',
  granularity: 'hour' as const,
};

beforeEach(() => {
  setActivePinia(createPinia());
  vi.clearAllMocks();
});

describe('useReportStore', () => {
  it('merges filters and loads the dashboard', async () => {
    vi.mocked(reportApi.dashboard).mockResolvedValue({
      data: { data: { period, kpi: {}, trend: [], by_channel: [], top_variants: [], cash_summary: {}, alerts: {}, previous_kpi: {}, delta_percent: {} } },
    } as never);

    const store = useReportStore();
    store.setFilters({ preset: '30d' });

    expect(store.filters.preset).toBe('30d');
    expect(await store.loadDashboard()).toBe(true);
    expect(store.dashboard).not.toBeNull();
    expect(store.isLoading).toBe(false);
  });

  it('stores the paginated products payload', async () => {
    vi.mocked(reportApi.products).mockResolvedValue({
      data: { data: [{ group_id: 1 }], meta: { current_page: 2, last_page: 3, per_page: 20, total: 41 }, period },
    } as never);

    const store = useReportStore();
    await store.loadProducts({ page: 2 });

    expect(store.products?.meta.current_page).toBe(2);
    expect(store.products?.data).toHaveLength(1);
  });

  it('maps a failed load to errorMessage', async () => {
    vi.mocked(reportApi.sales).mockRejectedValue({ response: { data: { message: 'Gagal dari server.' } } });

    const store = useReportStore();

    expect(await store.loadSales()).toBe(false);
    expect(store.errorMessage).toBe('Gagal dari server.');
  });

  it('loads the warehouse overview', async () => {
    vi.mocked(reportApi.inventoryOverview).mockResolvedValue({
      data: { data: { active_raw_materials_count: 3 } },
    } as never);

    const store = useReportStore();

    expect(await store.loadInventoryOverview()).toBe(true);
    expect(store.inventoryOverview?.active_raw_materials_count).toBe(3);
  });

  it('uses the Content-Disposition filename when exporting CSV', async () => {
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
    vi.mocked(reportApi.exportCsv).mockResolvedValue({
      data: new Blob(['a,b'], { type: 'text/csv' }),
      headers: {
        'content-disposition': 'attachment; filename="laporan-produk-OUTLET-01.csv"',
      },
    } as never);

    let downloadedName = '';
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (
      this: HTMLAnchorElement,
    ) {
      downloadedName = this.download;
    });

    const store = useReportStore();

    expect(await store.exportCsv('products')).toBe(true);
    expect(downloadedName).toBe('laporan-produk-OUTLET-01.csv');
  });
});
