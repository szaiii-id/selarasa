// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import ReportDateRangePicker from '@/features/reports/components/ReportDateRangePicker.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { useRawMaterialStore } from '@/features/inventory/materials/stores/rawMaterialStore';
import { useRawMaterialCategoryStore } from '@/features/inventory/categories/stores/rawMaterialCategoryStore';
import type { UserRole } from '@shared/types/auth';
import InventoryReportIndex from '../InventoryReportIndex.vue';

const { routeState, replaceMock, apiMocks } = vi.hoisted(() => {
  const routeState: { path: string; query: Record<string, unknown> } = {
    path: '/reports/inventory',
    query: {},
  };
  const replaceMock = vi.fn(async (to: { path?: string; query?: Record<string, unknown> }) => {
    if (to.path) routeState.path = to.path;
    routeState.query = { ...to.query };
  });
  const apiMocks = {
    summary: vi.fn(),
    adjustments: vi.fn(),
    waste: vi.fn(),
    variance: vi.fn(),
    stockCard: vi.fn(),
    exportCsv: vi.fn(),
  };
  return { routeState, replaceMock, apiMocks };
});

vi.mock('vue-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-router')>();
  return {
    ...actual,
    useRoute: () => routeState,
    useRouter: () => ({ replace: replaceMock }),
  };
});

vi.mock('@/features/reports/api/inventoryReportApi', () => ({
  inventoryReportApi: apiMocks,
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

const meta = { current_page: 1, last_page: 1, per_page: 15, total: 1 };

const makeSummary = (
  totals: Record<string, unknown> = {},
  row: Record<string, unknown> = {},
) => {
  const totalsPayload = {
    material_count: 1,
    movement_count: 5,
    opening_qty: '5.0000',
    inbound_qty: '10.0000',
    sale_out_qty: '-3.0000',
    waste_out_qty: '-1.0000',
    manual_out_qty: '0.0000',
    adjustment_qty: '2.0000',
    reversal_qty: '1.0000',
    net_change_qty: '9.0000',
    closing_qty: '14.0000',
    opening_value: '0.00',
    value_delta: '2800.00',
    closing_value: '2800.00',
    unvalued_movements_count: 0,
    has_legacy_unvalued: false,
    ...totals,
  };

  return {
    period,
    totals: totalsPayload,
    data: [
      {
        raw_material_id: 7,
        sku: 'RM-7',
        name: 'Beras Laporan',
        category_id: 1,
        category_name: 'Bahan Pokok',
        base_unit_code: 'kg',
        opening_qty: '5.0000',
        inbound_qty: '10.0000',
        sale_out_qty: '-3.0000',
        waste_out_qty: '-1.0000',
        manual_out_qty: '0.0000',
        adjustment_qty: '2.0000',
        reversal_qty: '1.0000',
        net_change_qty: '9.0000',
        closing_qty: '14.0000',
        movement_count: 5,
        opening_value: '0.00',
        value_delta: '2800.00',
        closing_value: '2800.00',
        unvalued_movements_count: 0,
        has_legacy_unvalued: false,
        ...row,
      },
    ],
    meta,
  };
};

const adjustmentsResponse = {
  period,
  totals: {
    adjustment_count: 1,
    surplus_count: 1,
    deficit_count: 0,
    total_surplus_qty: '2.0000',
    total_deficit_qty: '0.0000',
    net_variance_qty: '2.0000',
    value_delta: '950.00',
    unvalued_movements_count: 0,
    has_legacy_unvalued: false,
  },
  data: [
    {
      id: 21,
      raw_material_id: 7,
      sku: 'RM-7',
      material_name: 'Beras Laporan',
      category_id: 1,
      category_name: 'Bahan Pokok',
      movement_type: 'MANUAL_ADJUST',
      qty_system: '10.0000',
      qty_actual: '12.0000',
      variance_qty: '2.0000',
      direction: 'surplus',
      reason: 'Koreksi stok',
      reference_id: 'REF-ADJ',
      is_reversed: false,
      reversed_by_movement_id: null,
      user_id: 'u1',
      user_name: 'Admin',
      approved_by: 'u2',
      approver_name: 'Manager',
      user: { id: 'u1', name: 'Admin', role: 'admin' },
      approver: { id: 'u2', name: 'Manager' },
      created_at: '2026-12-24T01:00:00+00:00',
      created_at_local: '2026-12-24 09:00:00',
      value_delta: '950.00',
      is_unvalued: false,
    },
  ],
  meta,
};

const varianceResponse = {
  period,
  bom_source: 'current_recipe',
  anchor_status: 'anchored',
  anchor: { posted_opname_count: 1 },
  totals: {
    material_count: 1,
    theoretical_qty: '20.0000',
    actual_usage_qty: '19.0000',
    variance_qty: '-1.0000',
    unexplained_variance_qty: '-5.0000',
    variance_value: '-1000.00',
    has_legacy_unvalued: true,
  },
  data: [
    {
      raw_material_id: 7,
      sku: 'RM-7',
      name: 'Beras Laporan',
      category_id: 1,
      category_name: 'Bahan Pokok',
      base_unit_code: 'kg',
      opening_qty: '100.0000',
      inbound_qty: '50.0000',
      closing_qty: '131.0000',
      sale_usage_qty: '10.0000',
      waste_usage_qty: '4.0000',
      other_usage_qty: '5.0000',
      actual_usage_qty: '19.0000',
      theoretical_qty: '20.0000',
      variance_qty: '-1.0000',
      variance_percent: '-5.00',
      unexplained_variance_qty: '-5.0000',
      is_anchored: true,
      variance_value: '-1000.00',
    },
  ],
  meta,
};

const wasteResponse = {
  period,
  kpis: {
    waste_count: 2,
    reversed_count: 1,
    gross_waste_qty: '6.0000',
    reversed_waste_qty: '4.0000',
    net_waste_qty: '2.0000',
    net_sale_out_qty: '5.0000',
    waste_rate_percent: '40.00',
    net_waste_value: '2000.00',
    unvalued_movements_count: 0,
    has_legacy_unvalued: false,
  },
  top_waste_drivers: [
    {
      raw_material_id: 7,
      sku: 'RM-7',
      material_name: 'Beras Laporan',
      category_id: 1,
      category_name: 'Bahan Pokok',
      waste_count: 2,
      gross_waste_qty: '6.0000',
      reversed_waste_qty: '4.0000',
      net_waste_qty: '2.0000',
      net_waste_value: '2000.00',
    },
  ],
  by_reason: [
    {
      reason: 'Kemasan rusak',
      waste_count: 2,
      gross_waste_qty: '6.0000',
      reversed_waste_qty: '4.0000',
      net_waste_qty: '2.0000',
      net_waste_value: '2000.00',
    },
  ],
  trend: [
    {
      date: '2026-12-24',
      label: '24 Des',
      gross_waste_qty: '6.0000',
      reversed_waste_qty: '4.0000',
      net_waste_qty: '2.0000',
      net_sale_out_qty: '5.0000',
      waste_rate_percent: '40.00',
      net_waste_value: '2000.00',
    },
  ],
  data: [
    {
      id: 31,
      raw_material_id: 7,
      sku: 'RM-7',
      material_name: 'Beras Laporan',
      category_id: 1,
      category_name: 'Bahan Pokok',
      movement_type: 'WASTE_OUT',
      waste_qty: '6.0000',
      reversed_qty: '4.0000',
      net_waste_qty: '2.0000',
      is_reversed: true,
      reversed_by_movement_id: 32,
      reason: 'Kemasan rusak',
      reference_id: 'REF-WASTE',
      user_id: 'u1',
      user_name: 'Admin',
      user: { id: 'u1', name: 'Admin', role: 'admin' },
      created_at: '2026-12-24T01:00:00+00:00',
      created_at_local: '2026-12-24 09:00:00',
      value_delta: '-2000.00',
    },
  ],
  meta,
};

const makeStockCard = (withCosts = true) => ({
  period,
  material: {
    raw_material_id: 7,
    sku: 'RM-7',
    name: 'Beras Laporan',
    category_id: 1,
    category_name: 'Bahan Pokok',
    base_unit_code: 'kg',
  },
  period_opening_qty: '5.0000',
  period_closing_qty: '14.0000',
  period_opening_value: '0.00',
  period_closing_value: '2800.00',
  value_delta: '2800.00',
  unvalued_movements_count: 0,
  has_legacy_unvalued: false,
  data: [
    {
      id: 41,
      created_at: '2026-12-24T01:00:00+00:00',
      created_at_local: '2026-12-24 09:00:00',
      movement_type: 'PURCHASE_IN',
      raw_material_id: 7,
      sku: 'RM-7',
      material_name: 'Beras Laporan',
      category_id: 1,
      category_name: 'Bahan Pokok',
      qty_delta: '10.0000',
      balance_before: '5.0000',
      balance_after: '15.0000',
      reason: 'Pembelian supplier',
      reference_id: 'REF-BELI',
      reference_movement_id: null,
      is_reversal: false,
      reversed_by_movement_id: null,
      user_id: 'u1',
      user_name: 'Admin',
      user: { id: 'u1', name: 'Admin', role: 'admin' },
      ...(withCosts
        ? {
            unit_cost_snapshot: '950.0000',
            gross_total_cost: '9500.00',
            discount_amount: '0.00',
            allocated_extra_cost: '0.00',
            net_total_cost: '9500.00',
            wac_before: '950.0000',
            wac_after: '950.0000',
            value_before: '0.00',
            value_delta: '9500.00',
            value_after: '9500.00',
            cost_source: 'purchase',
            cost_input_mode: 'total',
            is_unvalued: false,
          }
        : {}),
    },
  ],
  meta,
});

const setRole = (role: UserRole) => {
  const authStore = useAuthStore();
  authStore.user = {
    id: '1',
    name: role === 'admin' ? 'Admin' : 'Pengguna',
    username: role,
    role,
    is_active: true,
    joined_at: null,
  };
};

const setOutlets = (outletsActive = true) => {
  const outletStore = useActiveOutletStore();
  outletStore.setOutlets([
    {
      id: 1,
      code: 'OUTLET-01',
      name: 'Outlet Utama',
      timezone: 'Asia/Makassar',
      is_active: outletsActive,
      is_primary: true,
    },
    {
      id: 2,
      code: 'OUTLET-02',
      name: 'Outlet Jakarta',
      timezone: 'Asia/Jakarta',
      is_active: true,
      is_primary: false,
    },
  ]);
  outletStore.setActiveOutlet(1);
};

const mountPage = () =>
  mount(InventoryReportIndex, {
    global: {
      stubs: {
        Teleport: true,
        Transition: false,
      },
    },
  });

describe('InventoryReportIndex.vue', () => {
  beforeEach(() => {
    Object.defineProperty(window, 'localStorage', {
      value: {
        getItem: vi.fn(() => null),
        setItem: vi.fn(),
        removeItem: vi.fn(),
      },
      configurable: true,
    });
    setActivePinia(createPinia());
    vi.clearAllMocks();
    routeState.path = '/reports/inventory';
    routeState.query = {};

    setRole('admin');
    setOutlets();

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

    const materialStore = useRawMaterialStore();
    materialStore.materials = [
      {
        id: 7,
        sku: 'RM-7',
        name: 'Beras Laporan',
        category_id: 1,
        unit: 'kg',
        current_stock: 14,
        minimum_stock: 2,
        is_active: true,
        is_low_stock: false,
        created_at: null,
        updated_at: null,
      },
    ] as never;
    vi.spyOn(materialStore, 'fetchMaterials').mockResolvedValue();

    const categoryStore = useRawMaterialCategoryStore();
    categoryStore.allCategories = [
      { id: 1, name: 'Bahan Pokok', description: null, created_at: null, updated_at: null },
    ];
    vi.spyOn(categoryStore, 'fetchCategories').mockResolvedValue();

    apiMocks.summary.mockResolvedValue({ data: makeSummary() });
    apiMocks.adjustments.mockResolvedValue({ data: adjustmentsResponse });
    apiMocks.waste.mockResolvedValue({ data: wasteResponse });
    apiMocks.variance.mockResolvedValue({ data: varianceResponse });
    apiMocks.stockCard.mockResolvedValue({ data: makeStockCard() });
    apiMocks.exportCsv.mockResolvedValue({
      data: new Blob(['a,b'], { type: 'text/csv' }),
      headers: {},
    });
  });

  it('canonicalizes missing/invalid tab and syncs tab buttons to query', async () => {
    routeState.query = {};
    const wrapper = mountPage();
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith({
      path: '/reports/inventory',
      query: { tab: 'ringkasan' },
    });
    expect(apiMocks.summary).toHaveBeenCalledTimes(1);

    replaceMock.mockClear();
    await wrapper.find('[data-tab="waste"]').trigger('click');
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith({
      path: '/reports/inventory',
      query: { tab: 'waste' },
    });
    expect(apiMocks.waste).toHaveBeenCalledTimes(1);
  });

  it('shows admin money values, legacy-unvalued banner, and em dash for null totals', async () => {
    apiMocks.summary.mockResolvedValue({
      data: makeSummary(
        {
          opening_value: null,
          value_delta: null,
          closing_value: null,
          unvalued_movements_count: 2,
          has_legacy_unvalued: true,
        },
        {
          opening_value: null,
          value_delta: null,
          closing_value: null,
          unvalued_movements_count: 2,
          has_legacy_unvalued: true,
        },
      ),
    });

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('[data-testid="legacy-unvalued-banner"]').exists()).toBe(true);
    expect(wrapper.find('[data-testid="legacy-unvalued-banner"]').text()).toContain('2 mutasi historis');
    expect(wrapper.text()).toContain('Jumlah Bahan');
    expect(wrapper.text()).toContain('Nilai Awal');
    expect(wrapper.text()).toContain('—');
    expect(wrapper.find('[title="Belum bernilai"]').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('Rp 0');
  });

  it('renders formatted Rupiah for admin when totals are valued', async () => {
    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.text()).toContain('Rp 2.800');
    expect(wrapper.text()).toContain('Beras Laporan');
  });

  it('renders qty-only summary for inventory with no Rupiah or cost fields', async () => {
    setRole('inventory');
    apiMocks.summary.mockResolvedValue({
      data: makeSummary(
        {
          opening_value: undefined,
          value_delta: undefined,
          closing_value: undefined,
          unvalued_movements_count: undefined,
          has_legacy_unvalued: undefined,
        },
        {
          opening_value: undefined,
          value_delta: undefined,
          closing_value: undefined,
          unvalued_movements_count: undefined,
          has_legacy_unvalued: undefined,
        },
      ),
    });

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.text()).toContain('Jumlah Bahan');
    expect(wrapper.text()).toContain('Beras Laporan');
    expect(wrapper.text()).not.toContain('Rp');
    expect(wrapper.find('[data-testid="legacy-unvalued-banner"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Nilai Awal');
  });

  it('drills down from summary row to stock card while preserving date range', async () => {
    const wrapper = mountPage();
    await flushPromises();

    const picker = wrapper.findComponent(ReportDateRangePicker);
    await picker.vm.$emit('change', {
      preset: 'custom',
      date_from: '2026-12-01',
      date_to: '2026-12-10',
    });
    await flushPromises();

    expect(apiMocks.summary).toHaveBeenLastCalledWith(
      expect.objectContaining({ date_from: '2026-12-01', date_to: '2026-12-10' }),
    );

    replaceMock.mockClear();
    await wrapper.find('[data-testid="summary-row"] button').trigger('click');
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith({
      path: '/reports/inventory',
      query: { tab: 'kartu-stok', raw_material_id: 7 },
    });
    expect(apiMocks.stockCard).toHaveBeenCalledWith(
      expect.objectContaining({
        raw_material_id: 7,
        date_from: '2026-12-01',
        date_to: '2026-12-10',
      }),
    );
    expect(wrapper.text()).toContain('Saldo Awal');
    expect(wrapper.text()).toContain('Beras Laporan');
  });

  it('reuses TrendChart and drills down from a waste driver to stock card', async () => {
    routeState.query = { tab: 'waste' };
    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('[data-testid="trend-chart"]').exists()).toBe(true);
    expect(wrapper.text()).toContain('Gross Waste');
    expect(wrapper.text()).toContain('Kemasan rusak');
    expect(wrapper.text()).toContain('40.00%');

    replaceMock.mockClear();
    await wrapper.findAll('button').find((button) => button.text() === 'Beras Laporan')?.trigger('click');
    await flushPromises();

    expect(replaceMock).toHaveBeenCalledWith({
      path: '/reports/inventory',
      query: { tab: 'kartu-stok', raw_material_id: 7 },
    });
    expect(apiMocks.stockCard).toHaveBeenCalledWith(
      expect.objectContaining({ raw_material_id: 7 }),
    );
  });

  it('renders the BOM variance tab with explicit current_recipe and anchored banner', async () => {
    routeState.query = { tab: 'variance' };
    const wrapper = mountPage();
    await flushPromises();

    expect(apiMocks.variance).toHaveBeenCalledWith(
      expect.objectContaining({ sort: 'name_asc', page: 1 }),
    );
    expect(wrapper.text()).toContain('Variansi BOM');
    expect(wrapper.text()).toContain('current_recipe');
    expect(wrapper.text()).toContain('anchored');
    expect(wrapper.text()).toContain('Beras Laporan');
    expect(wrapper.text()).toContain('-5.00%');
    expect(wrapper.find('[data-testid="variance-legacy-unvalued-banner"]').exists()).toBe(true);
  });

  it('remounts the report workspace and refetches when the active outlet changes', async () => {
    const wrapper = mountPage();
    await flushPromises();
    expect(apiMocks.summary).toHaveBeenCalledTimes(1);

    await wrapper.find('input[aria-label="Cari bahan ringkasan"]').setValue('beras');
    const outletStore = useActiveOutletStore();
    outletStore.setActiveOutlet(2);
    await flushPromises();

    expect(apiMocks.summary).toHaveBeenCalledTimes(2);
    expect(
      wrapper.find<HTMLInputElement>('input[aria-label="Cari bahan ringkasan"]').element.value,
    ).toBe('');
    expect(apiMocks.summary).toHaveBeenLastCalledWith(
      expect.not.objectContaining({ search: 'beras' }),
    );
  });

  it('shows the admin audit notice on an inactive outlet and still loads data', async () => {
    setOutlets(false);
    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('[data-testid="inventory-outlet-inactive-notice"]').exists()).toBe(true);
    expect(wrapper.text()).toContain('Mode audit baca saja');
    expect(wrapper.text()).toContain('Beras Laporan');
  });

  it('shows a clean 409 outlet_inactive error state for manager/inventory', async () => {
    setRole('manager');
    setOutlets(false);
    apiMocks.summary.mockRejectedValueOnce({
      response: { status: 409, data: { message: 'outlet_inactive' } },
    });

    const wrapper = mountPage();
    await flushPromises();

    const error = wrapper.find('[data-testid="inventory-report-error"]');
    expect(error.exists()).toBe(true);
    expect(error.text()).toContain('Outlet aktif sedang nonaktif');
    expect(error.text()).not.toBe('');
  });

  it('opens MovementDetailModal from stock card without rendering cost blocks for inventory', async () => {
    setRole('inventory');
    routeState.query = { tab: 'kartu-stok', raw_material_id: 7 };
    apiMocks.stockCard.mockResolvedValue({ data: makeStockCard(false) });

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('[data-testid="stock-card-row"]').exists()).toBe(true);
    expect(wrapper.text()).not.toContain('Rp');

    await wrapper.find('[data-testid="stock-card-row"]').trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Movement #41');
    expect(wrapper.text()).toContain('Pembelian supplier');
    expect(wrapper.text()).not.toContain('Sumber biaya');
    expect(wrapper.text()).not.toContain('WAC');
  });

  it('exports the active tab with its filters', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find('[data-testid="inventory-export-csv"]').trigger('click');
    await flushPromises();

    expect(apiMocks.exportCsv).toHaveBeenCalledWith('summary', { preset: 'today' });
  });
});
