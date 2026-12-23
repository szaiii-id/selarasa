import { mount } from '@vue/test-utils';
import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createTestingPinia } from '@pinia/testing';
import Dashboard from '@/pages/Dashboard.vue';
import type { DashboardReport, InventoryOverview, ReportKpi } from '@shared/types/report';

vi.mock('vue-router', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-router')>();
  return {
    ...actual,
    useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
    useRoute: () => ({ query: {} }),
  };
});

const kpi = (overrides: Partial<ReportKpi> = {}): ReportKpi => ({
  completed_order_count: 10,
  subtotal_amount: '1000000.00',
  service_charge_amount: '30000.00',
  item_tax_amount: '96363.64',
  service_charge_tax_amount: '3000.00',
  tax_amount: '99363.64',
  rounding_amount: '0.00',
  grand_total: '1093000.00',
  commission_amount: '80000.00',
  net_proceeds: '920000.00',
  merchant_payout_estimate: '1013000.00',
  aov: '109300.00',
  costed_order_count: 9,
  uncosted_order_count: 1,
  not_applicable_order_count: 0,
  hpp_coverage_percent: '90.00',
  costed_net_proceeds: '820000.00',
  costed_total_hpp: '288000.00',
  gross_margin_amount: '532000.00',
  food_cost_percent: '35.12',
  gross_margin_percent: '64.88',
  ...overrides,
});

const dashboard = (): DashboardReport => ({
  period: {
    preset: 'today',
    timezone: 'Asia/Makassar',
    date_from: '2026-12-23',
    date_to: '2026-12-23',
    previous_date_from: '2026-12-22',
    previous_date_to: '2026-12-22',
    granularity: 'hour',
  },
  kpi: kpi(),
  previous_kpi: kpi(),
  delta_percent: { grand_total: '12.50', net_proceeds: '10.20', gross_margin_percent: '-1.20' },
  trend: [
    { bucket: '2026-12-23T08:00:00+08:00', label: '08:00', order_count: 2, grand_total: '231000.00', net_proceeds: '200000.00' },
  ],
  by_channel: [
    {
      channel_code: 'dine_in',
      channel_name: 'Dine In',
      channel_type: 'direct',
      order_count: 6,
      grand_total: '693000.00',
      commission_amount: '0.00',
      net_proceeds: '600000.00',
      costed_order_count: 5,
      hpp_coverage_percent: '83.33',
      food_cost_percent: '32.00',
    },
  ],
  top_variants: [
    { product_variant_id: 10, product_name: 'Latte', variant_name: 'Large', quantity: 4, subtotal: '116000.00' },
  ],
  cash_summary: {
    reconciled_shift_count: 2,
    balanced_count: 0,
    short_count: 1,
    over_count: 1,
    total_variance: '-3000.00',
    excluded_shift_counts: { open: 0, pending_count: 1, legacy_unreconciled: 1 },
  },
  alerts: {
    uncosted_orders_count: 1,
    post_close_voids_today_count: 1,
    post_close_voids_today_total: '50000.00',
    pending_count_shifts: 1,
    unnoted_variance_shifts: 1,
    low_stock_materials_count: 3,
  },
});

const inventoryOverview = (): InventoryOverview => ({
  date: '2026-12-23',
  timezone: 'Asia/Makassar',
  active_raw_materials_count: 24,
  low_stock_count: 1,
  low_stock_materials: [
    { raw_material_id: 5, name: 'Susu UHT', stock_qty: '2.5000', minimum_stock: '5.0000', unit_code: 'L' },
  ],
  movements_today_counts: { PURCHASE_IN: 2, SALE_OUT: 18 },
  active_products_count: 12,
  active_variants_count: 20,
});

const mountDashboard = (role: string, reportState: Record<string, unknown> = {}) =>
  mount(Dashboard, {
    global: {
      plugins: [
        createTestingPinia({
          initialState: {
            auth: { user: { name: 'Budi Tester', role } },
            report: { filters: { preset: 'today' }, ...reportState },
          },
        }),
      ],
      stubs: { RouterLink: true },
    },
  });

describe('Dashboard.vue', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('renders the financial dashboard for admin', () => {
    const wrapper = mountDashboard('admin', { dashboard: dashboard() });
    const text = wrapper.text();

    expect(wrapper.find('h1').text()).toBe('Dashboard');
    expect(text).toContain('Budi Tester');
    expect(text).toContain('Grand Total');
    expect(text).toContain('Rp 1.093.000');
    expect(text).toContain('Gross Margin');
    expect(text).toContain('64.88%');
    expect(text).toContain('Dine In');
    expect(text).toContain('Latte · Large');
    expect(text).toContain('Selisih Kas Shift');
    expect(wrapper.find('[data-testid="trend-chart"]').exists()).toBe(true);
  });

  it('renders the warehouse dashboard for inventory without money figures', () => {
    const wrapper = mountDashboard('inventory', { inventoryOverview: inventoryOverview() });
    const text = wrapper.text();

    expect(text).toContain('Bahan Aktif');
    expect(text).toContain('Susu UHT');
    expect(text).toContain('min 5.0000');
    expect(text).toContain('SALE_OUT');
    expect(text).not.toContain('Grand Total');
    expect(text).not.toContain('Rp');
  });

  it('shows the error state with a retry action', () => {
    const wrapper = mountDashboard('admin', { errorMessage: 'Gagal memuat dashboard.' });

    expect(wrapper.text()).toContain('Gagal memuat dashboard.');
    expect(wrapper.text()).toContain('Muat Ulang');
  });
});
