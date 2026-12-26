// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import ConsolidatedReportIndex from '../ConsolidatedReportIndex.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useActiveOutletStore } from '@/shared/stores/activeOutletStore';
import { consolidatedReportApi } from '@/features/reports/consolidated/api/consolidatedReportApi';

const { routeState, replaceMock } = vi.hoisted(() => {
  const routeState: { path: string; query: Record<string, unknown> } = {
    path: '/reports/consolidated',
    query: { tab: 'penjualan' },
  };
  const replaceMock = vi.fn(async (to: { path?: string; query?: Record<string, unknown> }) => {
    if (to.path) routeState.path = to.path;
    if (to.query) routeState.query = { ...to.query };
  });
  return { routeState, replaceMock };
});

vi.mock('vue-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-router')>();
  return {
    ...actual,
    useRoute: () => routeState,
    useRouter: () => ({ replace: replaceMock }),
  };
});

vi.mock('@/features/reports/consolidated/api/consolidatedReportApi', () => ({
  consolidatedReportApi: {
    sales: vi.fn(),
    inventory: vi.fn(),
    exportCsv: vi.fn(),
  },
}));

const outlets = [
  {
    id: 1,
    code: 'OUTLET-01',
    name: 'Outlet Utama',
    timezone: 'Asia/Makassar',
    is_active: true,
    is_primary: true,
  },
  {
    id: 2,
    code: 'OUTLET-02',
    name: 'Outlet Dua',
    timezone: 'Asia/Jakarta',
    is_active: true,
    is_primary: false,
  },
];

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
  outlets: [
    {
      id: 1,
      code: 'OUTLET-01',
      name: 'Outlet Utama',
      timezone: 'Asia/Makassar',
      is_active: true,
      date_from: '2026-12-26',
      date_to: '2026-12-26',
      window_start_utc: '2026-12-25T16:00:00+00:00',
      window_end_utc: '2026-12-26T16:00:00+00:00',
    },
    {
      id: 2,
      code: 'OUTLET-02',
      name: 'Outlet Dua',
      timezone: 'Asia/Jakarta',
      is_active: true,
      date_from: '2026-12-26',
      date_to: '2026-12-26',
      window_start_utc: '2026-12-25T17:00:00+00:00',
      window_end_utc: '2026-12-26T17:00:00+00:00',
    },
  ],
  total_outlets: 2,
  include_inactive: false,
  tz_mode: 'outlet_local' as const,
  reference_timezone: null,
};

const salesResponse = {
  period,
  meta,
  data: {
    summary: {
      completed_order_count: 5,
      subtotal_amount: '280000.00',
      service_charge_amount: '0.00',
      item_tax_amount: '0.00',
      service_charge_tax_amount: '0.00',
      tax_amount: '0.00',
      rounding_amount: '0.00',
      grand_total: '280000.00',
      commission_amount: '0.00',
      net_proceeds: '252000.00',
      merchant_payout_estimate: '252000.00',
      aov_total: '56000.00',
      costed_order_count: 4,
      uncosted_order_count: 1,
      unvalued_order_count: 1,
      not_applicable_order_count: 0,
      hpp_coverage_percent: '80.00',
      costed_net_proceeds: '207000.00',
      costed_total_hpp: '89000.00',
      gross_margin_amount: '118000.00',
      gross_margin_pct: '57.00',
      food_cost_pct: '43.00',
    },
    by_outlet: [
      {
        outlet_id: 1,
        outlet_code: 'OUTLET-01',
        outlet_name: 'Outlet Utama',
        timezone: 'Asia/Makassar',
        is_active: true,
        date_from: '2026-12-26',
        date_to: '2026-12-26',
        window_start_utc: '2026-12-25T16:00:00+00:00',
        window_end_utc: '2026-12-26T16:00:00+00:00',
        completed_order_count: 3,
        subtotal_amount: '170000.00',
        service_charge_amount: '0.00',
        item_tax_amount: '0.00',
        service_charge_tax_amount: '0.00',
        tax_amount: '0.00',
        rounding_amount: '0.00',
        grand_total: '170000.00',
        commission_amount: '0.00',
        net_proceeds: '153000.00',
        merchant_payout_estimate: '153000.00',
        aov_total: '56666.67',
        costed_order_count: 2,
        uncosted_order_count: 1,
        unvalued_order_count: 1,
        not_applicable_order_count: 0,
        hpp_coverage_percent: '66.67',
        costed_net_proceeds: '108000.00',
        costed_total_hpp: '56000.00',
        gross_margin_amount: '52000.00',
        gross_margin_pct: '48.15',
        food_cost_pct: '51.85',
      },
    ],
    trend: [
      {
        date: '2026-12-26',
        completed_order_count: 5,
        grand_total: '280000.00',
        net_proceeds: '252000.00',
      },
    ],
  },
};

const inventoryResponse = {
  period,
  meta,
  data: {
    summary: {
      outlet_count: 2,
      inventory_qty: '13.0000',
      movement_count: '2',
      net_qty_change: '-6.0000',
      inbound_qty: '0.0000',
      outbound_qty: '0.0000',
      transfer_in_qty: '0.0000',
      transfer_out_qty: '-6.0000',
      transfer_return_qty: '0.0000',
      active_transfer_count: 1,
      active_transfer_item_count: 2,
      active_in_transit_qty: '6.0000',
      outlet_inventory_value: '11000.00',
      net_value_change: '-4000.00',
      unvalued_movements_count: '1',
      in_transit_value: '4000.00',
      in_transit_valued_item_count: 1,
      in_transit_unvalued_item_count: 1,
      has_unvalued_in_transit: true,
      total_company_inventory_value: '15000.00',
    },
    by_outlet: [
      {
        outlet_id: 1,
        outlet_code: 'OUTLET-01',
        outlet_name: 'Outlet Utama',
        timezone: 'Asia/Makassar',
        is_active: true,
        date_from: '2026-12-26',
        date_to: '2026-12-26',
        window_start_utc: '2026-12-25T16:00:00+00:00',
        window_end_utc: '2026-12-26T16:00:00+00:00',
        material_count: 2,
        inventory_qty: '8.0000',
        movement_count: 1,
        net_qty_change: '-6.0000',
        inbound_qty: '0.0000',
        outbound_qty: '0.0000',
        transfer_in_qty: '0.0000',
        transfer_out_qty: '-6.0000',
        transfer_return_qty: '0.0000',
        in_transit_out_count: 1,
        in_transit_in_count: 0,
        in_transit_out_qty: '6.0000',
        in_transit_in_qty: '0.0000',
        outlet_inventory_value: '6000.00',
        net_value_change: '-4000.00',
        unvalued_movements_count: 1,
        in_transit_out_value: '4000.00',
        in_transit_in_value: '0.00',
      },
    ],
    active_transfers: [
      {
        id: 91,
        transfer_number: 'TRF-OUTLET-01-20261226-0001',
        status: 'in_transit',
        source_outlet_id: 1,
        source_outlet_code: 'OUTLET-01',
        source_outlet_name: 'Outlet Utama',
        destination_outlet_id: 2,
        destination_outlet_code: 'OUTLET-02',
        destination_outlet_name: 'Outlet Dua',
        dispatched_at: '2026-12-26T03:00:00+00:00',
        in_transit_age_hours: 26,
        is_overdue_24h: true,
        is_critical_48h: false,
        item_count: 2,
        total_qty: '6.0000',
        value: '4000.00',
        valued_item_count: 1,
        unvalued_item_count: 1,
      },
    ],
  },
};

const qtyOnlyInventoryResponse = {
  ...inventoryResponse,
  data: {
    summary: {
      outlet_count: 1,
      inventory_qty: '8.0000',
      movement_count: '1',
      net_qty_change: '-6.0000',
      inbound_qty: '0.0000',
      outbound_qty: '0.0000',
      transfer_in_qty: '0.0000',
      transfer_out_qty: '-6.0000',
      transfer_return_qty: '0.0000',
      active_transfer_count: 1,
      active_transfer_item_count: 2,
      active_in_transit_qty: '6.0000',
    },
    by_outlet: [
      {
        outlet_id: 1,
        outlet_code: 'OUTLET-01',
        outlet_name: 'Outlet Utama',
        timezone: 'Asia/Makassar',
        is_active: true,
        date_from: '2026-12-26',
        date_to: '2026-12-26',
        window_start_utc: '2026-12-25T16:00:00+00:00',
        window_end_utc: '2026-12-26T16:00:00+00:00',
        material_count: 2,
        inventory_qty: '8.0000',
        movement_count: 1,
        net_qty_change: '-6.0000',
        inbound_qty: '0.0000',
        outbound_qty: '0.0000',
        transfer_in_qty: '0.0000',
        transfer_out_qty: '-6.0000',
        transfer_return_qty: '0.0000',
        in_transit_out_count: 1,
        in_transit_in_count: 0,
        in_transit_out_qty: '6.0000',
        in_transit_in_qty: '0.0000',
      },
    ],
    active_transfers: [
      {
        id: 91,
        transfer_number: 'TRF-OUTLET-01-20261226-0001',
        status: 'in_transit',
        source_outlet_id: 1,
        source_outlet_code: 'OUTLET-01',
        source_outlet_name: 'Outlet Utama',
        destination_outlet_id: 2,
        destination_outlet_code: 'OUTLET-02',
        destination_outlet_name: 'Outlet Dua',
        dispatched_at: '2026-12-26T03:00:00+00:00',
        in_transit_age_hours: 26,
        is_overdue_24h: true,
        is_critical_48h: false,
        item_count: 2,
        total_qty: '6.0000',
      },
    ],
  },
};

const setup = (role: 'admin' | 'inventory') => {
  const pinia = createPinia();
  setActivePinia(pinia);
  const authStore = useAuthStore();
  authStore.user = {
    id: 'user-1',
    name: role === 'admin' ? 'Admin Sela' : 'Staf Gudang',
    username: role,
    role,
    is_active: true,
  };
  const outletStore = useActiveOutletStore();
  outletStore.setOutlets(outlets);
  return { pinia };
};

const mountPage = (pinia: ReturnType<typeof createPinia>) =>
  mount(ConsolidatedReportIndex, {
    global: {
      plugins: [pinia],
      stubs: { RouterLink: RouterLinkStub },
    },
  });

beforeEach(() => {
  vi.clearAllMocks();
  routeState.query = { tab: 'penjualan' };
  vi.mocked(consolidatedReportApi.sales).mockResolvedValue({ data: salesResponse } as never);
  vi.mocked(consolidatedReportApi.inventory).mockResolvedValue({
    data: inventoryResponse,
  } as never);
});

describe('ConsolidatedReportIndex page', () => {
  it('shows sales KPIs and outlet timezone windows, then loads inventory with active transfers', async () => {
    const { pinia } = setup('admin');
    const wrapper = mountPage(pinia);
    await flushPromises();

    expect(wrapper.find('[data-tab="sales"]').attributes('aria-selected')).toBe('true');
    expect(wrapper.find('[data-testid="consolidated-sales-summary"]').text()).toContain('Grand Total');
    expect(wrapper.find('[data-testid="consolidated-aov-total"]').text()).toContain('56.000');
    expect(wrapper.find('[data-testid="consolidated-unvalued-orders"]').text()).toBe('1');
    expect(wrapper.findAll('[data-testid="outlet-timezone-badge"]')[0]!.text()).toBe('Asia/Makassar');

    await wrapper.find('[data-tab="inventory"]').trigger('click');
    await flushPromises();

    expect(consolidatedReportApi.inventory).toHaveBeenCalled();
    expect(wrapper.find('[data-testid="total-company-inventory-value"]').text()).toContain('15.000');
    expect(wrapper.find('[data-testid="consolidated-active-transfers"]').text()).toContain(
      'TRF-OUTLET-01-20261226-0001',
    );

    await wrapper.find('input[aria-label="Sertakan OUTLET-01"]').setValue(true);
    await wrapper.find('input[aria-label="Sertakan outlet nonaktif"]').setValue(true);
    await wrapper.find('select[aria-label="Mode zona waktu"]').setValue('reference_tz');
    await wrapper.find('select[aria-label="Zona waktu referensi"]').setValue('Asia/Jakarta');
    await wrapper.find('[data-testid="consolidated-apply"]').trigger('click');
    await flushPromises();

    expect(consolidatedReportApi.inventory).toHaveBeenLastCalledWith(
      expect.objectContaining({
        outlet_ids: [1],
        include_inactive: true,
        tz_mode: 'reference_tz',
        reference_timezone: 'Asia/Jakarta',
      }),
    );
  });

  it('hides financial tab, inactive switch and Rupiah valuation for the inventory role', async () => {
    routeState.query = { tab: 'stok' };
    vi.mocked(consolidatedReportApi.inventory).mockResolvedValue({
      data: qtyOnlyInventoryResponse,
    } as never);
    const { pinia } = setup('inventory');
    const wrapper = mountPage(pinia);
    await flushPromises();

    expect(wrapper.find('[data-tab="sales"]').exists()).toBe(false);
    expect(wrapper.find('input[aria-label="Sertakan outlet nonaktif"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="total-company-inventory-value"]').exists()).toBe(false);
    expect(wrapper.text()).not.toContain('Rp');
    expect(wrapper.text()).not.toContain('Total Company Inventory Value');
    expect(wrapper.find('[data-testid="consolidated-active-transfers"]').text()).toContain(
      'TRF-OUTLET-01-20261226-0001',
    );
  });
});
