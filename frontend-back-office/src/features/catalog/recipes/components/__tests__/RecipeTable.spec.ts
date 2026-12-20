import { describe, it, expect } from 'vitest';
import { mount, RouterLinkStub } from '@vue/test-utils';
import RecipeTable from '../RecipeTable.vue';
import type { RecipeOverviewRow } from '../../types/recipe';

const makeRow = (overrides: Partial<RecipeOverviewRow> = {}): RecipeOverviewRow => ({
  product_id: 1,
  product_name: 'Nasi Goreng',
  product_sku: 'NASI-01',
  category_id: 2,
  category_name: 'Makanan',
  variant_id: 10,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  is_active: true,
  stock_mode: 'recipe',
  recipe_version: 3,
  has_recipe: true,
  items: [],
  summary: {
    cost_status: 'complete',
    margin_status: 'healthy',
    target_food_cost_percent: '35.00',
    total_hpp: '6000.00',
    known_hpp_subtotal: '6000.00',
    uncosted_materials: [],
    outlet_price: '32000.00',
    gross_margin: '26000.00',
    food_cost_percent: '18.75',
  },
  ...overrides,
});

const mountTable = (props: Record<string, unknown> = {}) =>
  mount(RecipeTable, {
    props: {
      rows: [makeRow()],
      isLoading: false,
      errorMessage: null,
      canViewFinancials: true,
      ...props,
    },
    global: {
      stubs: { RouterLink: RouterLinkStub },
    },
  });

describe('RecipeTable.vue', () => {
  it('renders the variant identity and its recipe version', () => {
    const wrapper = mountTable();

    expect(wrapper.text()).toContain('Nasi Goreng');
    expect(wrapper.text()).toContain('NASI-01');
    expect(wrapper.text()).toContain('Regular');
    expect(wrapper.text()).toContain('Resep v3');
    expect(wrapper.text()).toContain('Makanan');
  });

  it('shows the financial columns to admin and manager', () => {
    const wrapper = mountTable();

    const headers = wrapper.findAll('th').map((header) => header.text());
    expect(headers).toContain('HPP');
    expect(headers).toContain('Harga outlet');
    expect(headers).toContain('Food cost');
    expect(headers).toContain('Margin');

    expect(wrapper.text()).toContain('6.000');
    expect(wrapper.text()).toContain('32.000');
    expect(wrapper.text()).toContain('18,75%');
    expect(wrapper.text()).toContain('target 35,00%');
    expect(wrapper.text()).toContain('Sehat');
  });

  it('hides every financial field from inventory', () => {
    const wrapper = mountTable({ canViewFinancials: false });

    const headers = wrapper.findAll('th').map((header) => header.text());
    expect(headers).not.toContain('HPP');
    expect(headers).not.toContain('Margin');
    expect(headers).toContain('Bahan');

    expect(wrapper.text()).not.toContain('6.000');
    expect(wrapper.text()).not.toContain('32.000');
    expect(wrapper.text()).toContain('Lihat Resep');
  });

  it('renders the margin status as text, not colour alone', () => {
    const wrapper = mountTable({
      rows: [
        makeRow({
          summary: {
            ...makeRow().summary!,
            margin_status: 'warning',
            food_cost_percent: '40.00',
          },
        }),
      ],
    });

    expect(wrapper.text()).toContain('Melebihi target');
  });

  it('marks the HPP as partial when costing is incomplete', () => {
    const wrapper = mountTable({
      rows: [
        makeRow({
          summary: {
            ...makeRow().summary!,
            cost_status: 'incomplete',
            margin_status: 'incomplete',
            total_hpp: null,
            known_hpp_subtotal: '4500.00',
          },
        }),
      ],
    });

    expect(wrapper.text()).toContain('4.500');
    expect(wrapper.text()).toContain('sebagian');
    expect(wrapper.text()).toContain('HPP belum lengkap');
  });

  it('renders the empty state when no rows match', () => {
    const wrapper = mountTable({ rows: [] });

    expect(wrapper.text()).toContain('Tidak ada varian yang cocok');
  });

  it('renders the error state and emits retry', async () => {
    const wrapper = mountTable({ errorMessage: 'Gagal memuat ringkasan resep.' });

    expect(wrapper.find('[role="alert"]').text()).toContain('Gagal memuat ringkasan resep.');

    await wrapper.find('[role="alert"] button').trigger('click');

    expect(wrapper.emitted('retry')).toHaveLength(1);
  });

  it('renders the loading state on the first load', () => {
    const wrapper = mountTable({ rows: [], isLoading: true });

    expect(wrapper.text()).toContain('Memuat ringkasan resep…');
  });
});
