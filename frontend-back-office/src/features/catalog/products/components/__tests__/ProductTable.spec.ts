import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ProductTable from '../ProductTable.vue';
import type { Product } from '@/features/catalog/products/types/product';

const product = (overrides: Partial<Product> = {}): Product => ({
  id: 1,
  category_id: 1,
  category: {
    id: 1,
    parent_id: null,
    name: 'Food',
    slug: 'food',
    sort_order: 0,
    is_active: true,
    created_at: null,
    updated_at: null,
  },
  name: 'Nasi Goreng',
  sku: 'NASI-01',
  stock_mode: 'recipe',
  is_taxable: true,
  is_service_chargeable: true,
  is_active: true,
  effectively_available: true,
  sort_order: 0,
  description: null,
  image_url: null,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountTable = (props: Record<string, unknown> = {}) =>
  mount(ProductTable, {
    props: {
      products: [],
      isLoading: false,
      errorMessage: null,
      canWrite: true,
      ...props,
    },
  });

describe('ProductTable.vue', () => {
  // =========================================================================
  // STATES
  // =========================================================================
  it('shows the loading state while the first page is pending', () => {
    const wrapper = mountTable({ isLoading: true });

    expect(wrapper.text()).toContain('Loading menu products…');
    expect(wrapper.find('table').exists()).toBe(false);
  });

  it('keeps the table visible while a loaded page refreshes', () => {
    const wrapper = mountTable({ isLoading: true, products: [product()] });

    expect(wrapper.find('table').exists()).toBe(true);
  });

  it('shows the error state and emits retry', async () => {
    const wrapper = mountTable({ errorMessage: 'Network down' });

    expect(wrapper.text()).toContain('Network down');

    const retry = wrapper.findAll('button').find((b) => b.text().includes('Try again'))!;
    await retry.trigger('click');

    expect(wrapper.emitted('retry')).toHaveLength(1);
  });

  it('shows the empty state when there is nothing to list', () => {
    const wrapper = mountTable();

    expect(wrapper.text()).toContain('No menu products yet');
  });

  // =========================================================================
  // CELLS & INDICATORS
  // =========================================================================
  it('renders the product, category, stock mode and tax/service chips', () => {
    const wrapper = mountTable({ products: [product()] });

    expect(wrapper.text()).toContain('Nasi Goreng');
    expect(wrapper.text()).toContain('NASI-01');
    expect(wrapper.text()).toContain('Food');
    expect(wrapper.text()).toContain('Recipe');
    expect(wrapper.text()).toContain('Tax');
    expect(wrapper.text()).toContain('Service');
  });

  it('marks an active but unavailable product as sold out', () => {
    const wrapper = mountTable({
      products: [product({ effectively_available: false })],
    });

    expect(wrapper.text()).toContain('Sold out');
    expect(wrapper.text()).not.toContain('Available');
  });

  it('marks an available product as available', () => {
    const wrapper = mountTable({ products: [product()] });

    expect(wrapper.text()).toContain('Available');
  });

  it('does not show the sold-out chip for an inactive product', () => {
    const wrapper = mountTable({
      products: [product({ is_active: false, effectively_available: false })],
    });

    expect(wrapper.text()).toContain('Inactive');
    expect(wrapper.text()).not.toContain('Sold out');
  });

  it('renders the product image when there is one', () => {
    const wrapper = mountTable({
      products: [product({ image_url: 'http://cdn/products/a.png' })],
    });

    expect(wrapper.find('img').attributes('src')).toBe('http://cdn/products/a.png');
  });

  // =========================================================================
  // ACTIONS
  // =========================================================================
  it('emits variants, edit and delete with the row payload', async () => {
    const row = product({ id: 5, name: 'Snack' });
    const wrapper = mountTable({ products: [row] });

    const buttons = wrapper.findAll('tbody button');
    await buttons.find((b) => b.text().includes('Variants'))!.trigger('click');
    await buttons.find((b) => b.text().includes('Edit'))!.trigger('click');
    await buttons.find((b) => b.text().includes('Delete'))!.trigger('click');

    expect(wrapper.emitted('variants')).toEqual([[row]]);
    expect(wrapper.emitted('edit')).toEqual([[row]]);
    expect(wrapper.emitted('delete')).toEqual([[row]]);
  });

  it('keeps only the Variants action for read-only roles', async () => {
    const wrapper = mountTable({ products: [product()], canWrite: false });

    const buttons = wrapper.findAll('tbody button');
    expect(buttons.map((b) => b.text())).toEqual(['Variants']);

    await buttons[0]!.trigger('click');
    expect(wrapper.emitted('variants')).toHaveLength(1);
    expect(wrapper.emitted('edit')).toBeUndefined();
    expect(wrapper.emitted('delete')).toBeUndefined();
  });
});
