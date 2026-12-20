import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import VariantPanel from '../VariantPanel.vue';
import type { Product, ProductVariant } from '@/features/catalog/products/types/product';

const product: Product = {
  id: 4,
  category_id: 1,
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
};

const variant = (overrides: Partial<ProductVariant> = {}): ProductVariant => ({
  id: 1,
  product_id: 4,
  name: 'Default',
  sku: 'NASI-DEFAULT',
  default_price: '28000.00',
  is_default: true,
  is_active: true,
  effectively_available: true,
  outlet_settings: [
    {
      id: 10,
      outlet_id: 1,
      product_variant_id: 1,
      price: '28000.00',
      is_available: true,
      unavailable_reason: null,
      created_at: null,
      updated_at: null,
    },
  ],
  sort_order: 0,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountPanel = (props: Record<string, unknown> = {}) =>
  mount(VariantPanel, {
    props: {
      product,
      variants: [],
      isLoading: false,
      errorMessage: null,
      conflictMessage: null,
      canWrite: true,
      ...props,
    },
  });

describe('VariantPanel.vue', () => {
  // =========================================================================
  // STATES
  // =========================================================================
  it('renders nothing without a product', () => {
    const wrapper = mountPanel({ product: null });

    expect(wrapper.find('section').exists()).toBe(false);
  });

  it('shows the loading state while the first fetch is pending', () => {
    const wrapper = mountPanel({ isLoading: true });

    expect(wrapper.text()).toContain('Loading variants…');
  });

  it('shows the fetch error and emits retry', async () => {
    const wrapper = mountPanel({ errorMessage: 'Network down' });

    expect(wrapper.text()).toContain('Network down');

    const retry = wrapper.findAll('button').find((b) => b.text().includes('Try again'))!;
    await retry.trigger('click');

    expect(wrapper.emitted('retry')).toHaveLength(1);
  });

  it('shows the empty state', () => {
    const wrapper = mountPanel();

    expect(wrapper.text()).toContain('No variants yet');
  });

  // =========================================================================
  // ROWS
  // =========================================================================
  it('renders the default flag, template price and status', () => {
    const wrapper = mountPanel({ variants: [variant()] });

    expect(wrapper.text()).toContain('Default');
    expect(wrapper.text()).toContain('28.000');
    expect(wrapper.text()).toContain('Active');
  });

  it('describes outlet assignment without inventing a price', () => {
    const wrapper = mountPanel({
      variants: [
        variant({ id: 1, outlet_settings: [] }),
        variant({
          id: 2,
          name: 'Large',
          is_default: false,
          outlet_settings: [
            {
              id: 11,
              outlet_id: 1,
              product_variant_id: 2,
              is_available: false,
              unavailable_reason: 'Out of stock',
              created_at: null,
              updated_at: null,
            },
          ],
        }),
      ],
    });

    expect(wrapper.text()).toContain('Unassigned');
    expect(wrapper.text()).toContain('Unavailable');
  });

  it('hides the price and action columns for inventory', () => {
    const wrapper = mountPanel({ variants: [variant()], canWrite: false });

    const headers = wrapper.findAll('thead th').map((th) => th.text());
    expect(headers).not.toContain('Price');
    expect(headers).not.toContain('Actions');
    expect(wrapper.findAll('tbody button')).toHaveLength(0);
  });

  // =========================================================================
  // ACTIONS
  // =========================================================================
  it('emits move-default only for non-default variants', async () => {
    const wrapper = mountPanel({ variants: [variant({ id: 2, name: 'Large', is_default: false })] });

    const button = wrapper.findAll('tbody button').find((b) => b.text() === 'Set default')!;
    await button.trigger('click');

    expect(wrapper.emitted('move-default')).toEqual([[variant({ id: 2, name: 'Large', is_default: false })]]);
  });

  it('emits edit, toggle-active and delete with the row', async () => {
    const row = variant({ id: 5, name: 'Jumbo' });
    const wrapper = mountPanel({ variants: [row] });

    const buttons = wrapper.findAll('tbody button');
    await buttons.find((b) => b.text() === 'Edit')!.trigger('click');
    await buttons.find((b) => b.text() === 'Deactivate')!.trigger('click');
    await buttons.find((b) => b.text() === 'Delete')!.trigger('click');

    expect(wrapper.emitted('edit')).toEqual([[row]]);
    expect(wrapper.emitted('toggle-active')).toEqual([[row]]);
    expect(wrapper.emitted('delete')).toEqual([[row]]);
  });

  it('offers Activate for an inactive variant', async () => {
    const wrapper = mountPanel({ variants: [variant({ is_active: false })] });

    const button = wrapper.findAll('tbody button').find((b) => b.text() === 'Activate')!;
    await button.trigger('click');

    expect(wrapper.emitted('toggle-active')).toHaveLength(1);
  });

  // =========================================================================
  // 409 CONFLICT
  // =========================================================================
  it('shows the 409 conflict message and lets it be dismissed', async () => {
    const message =
      'The default variant cannot be removed or deactivated. Transfer the default flag first.';
    const wrapper = mountPanel({ variants: [variant()], conflictMessage: message });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.text()).toContain(message);

    await wrapper.find('button[aria-label="Dismiss conflict message"]').trigger('click');
    expect(wrapper.emitted('dismiss-conflict')).toHaveLength(1);
  });
});
