import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import OutletSettingsModal from '../OutletSettingsModal.vue';
import type { Product, ProductVariant } from '@/features/catalog/products/types/product';

/** Inert mocked response payload; never used to resolve an outlet. */
const OUTLET_ID = 1;

const product = (overrides: Partial<Product> = {}): Product => ({
  id: 1,
  category_id: 3,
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

const variant = (overrides: Partial<ProductVariant> = {}): ProductVariant => ({
  id: 10,
  product_id: 1,
  name: 'Large',
  sku: 'NASI-LARGE',
  default_price: '28000.00',
  is_default: false,
  is_active: true,
  effectively_available: true,
  outlet_settings: [
    {
      id: 3,
      outlet_id: OUTLET_ID,
      product_variant_id: 10,
      price: '28000.00',
      is_available: false,
      unavailable_reason: 'Out of stock',
      created_at: null,
      updated_at: null,
    },
  ],
  sort_order: 0,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(OutletSettingsModal, {
    props: {
      isOpen: true,
      isLoading: false,
      variant: variant(),
      product: product(),
      errors: {},
      generalError: null,
      ...props,
    },
    global: { stubs: { Teleport: true, Transition: false } },
  });

describe('OutletSettingsModal.vue', () => {
  // =========================================================================
  // PREFILL / UNASSIGNED
  // =========================================================================
  it('prefills the current outlet row in id-ID format', () => {
    const wrapper = mountModal();

    expect(wrapper.find<HTMLInputElement>('#outlet-price').element.value).toBe('28.000');
    expect(wrapper.find<HTMLInputElement>('#outlet-reason').element.value).toBe('Out of stock');
    expect(wrapper.find<HTMLInputElement>('#outlet-available').element.checked).toBe(false);
  });

  it('never seeds the price from the template when the outlet row is missing', () => {
    const wrapper = mountModal({ variant: variant({ outlet_settings: [] }) });

    expect(wrapper.find<HTMLInputElement>('#outlet-price').element.value).toBe('');
    expect(wrapper.text()).toContain('no price at this outlet');
    expect(wrapper.text()).toContain('never used as a fallback');

    const submit = wrapper.findAll('button').find((b) => b.text().includes('Assign to outlet'))!;
    expect(submit.attributes('disabled')).toBeDefined();
  });

  // =========================================================================
  // VALIDATION
  // =========================================================================
  it('blocks an empty or malformed price instead of truncating it', async () => {
    const wrapper = mountModal({ variant: variant({ outlet_settings: [] }) });

    await wrapper.find('form').trigger('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();

    await wrapper.find('#outlet-price').setValue('10.9999');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')).toBeUndefined();
    expect(wrapper.text()).toContain('Enter an amount with at most two decimals.');
  });

  it('emits a normalized decimal payload, not the id-ID display', async () => {
    const wrapper = mountModal();

    await wrapper.find('#outlet-price').setValue('30.000');
    await wrapper.find('form').trigger('submit');

    const [payload] = wrapper.emitted('submit')![0] as [Record<string, unknown>];
    expect(payload).toMatchObject({ price: '30000.00' });
  });

  // =========================================================================
  // AVAILABILITY TOGGLE
  // =========================================================================
  it('clears and disables the reason when the variant is marked available', async () => {
    const wrapper = mountModal();

    const reason = wrapper.find<HTMLInputElement>('#outlet-reason');
    expect(reason.element.disabled).toBe(false);
    expect(reason.element.value).toBe('Out of stock');

    await wrapper.find('#outlet-available').setValue(true);

    expect(reason.element.value).toBe('');
    expect(reason.element.disabled).toBe(true);
  });

  it('sends a null reason when available and keeps it when unavailable', async () => {
    const wrapper = mountModal();

    await wrapper.find('#outlet-price').setValue('28.000');
    await wrapper.find('#outlet-available').setValue(true);
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')![0]).toEqual([
      { price: '28000.00', is_available: true, unavailable_reason: null },
    ]);

    await wrapper.find('#outlet-available').setValue(false);
    await wrapper.find('#outlet-reason').setValue('  Kitchen closed  ');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')![1]).toEqual([
      { price: '28000.00', is_available: false, unavailable_reason: 'Kitchen closed' },
    ]);
  });

  // =========================================================================
  // EFFECTIVE AVAILABILITY
  // =========================================================================
  it('derives effective availability from product, variant and outlet', async () => {
    const wrapper = mountModal();

    expect(wrapper.text()).toContain('Not sellable at this outlet');
    expect(wrapper.text()).toContain('it is marked unavailable at this outlet');

    await wrapper.find('#outlet-available').setValue(true);
    expect(wrapper.text()).toContain('Sellable at this outlet');

    await wrapper.setProps({ product: product({ is_active: false }) });
    expect(wrapper.text()).toContain('Not sellable at this outlet');
    expect(wrapper.text()).toContain('the product is inactive');

    await wrapper.setProps({ product: product(), variant: variant({ is_active: false }) });
    expect(wrapper.text()).toContain('the variant is inactive');
  });

  // =========================================================================
  // ERRORS
  // =========================================================================
  it('renders backend field errors (422)', () => {
    const wrapper = mountModal({
      errors: { price: ['The price must be a positive amount with at most two decimals.'] },
    });

    expect(wrapper.text()).toContain('The price must be a positive amount');
  });

  it('renders a general error as an alert', () => {
    const wrapper = mountModal({ generalError: 'This action is unauthorized.' });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.exists()).toBe(true);
    expect(alert.text()).toContain('This action is unauthorized.');
  });

  // =========================================================================
  // CLOSE
  // =========================================================================
  it('closes on cancel', async () => {
    const wrapper = mountModal();

    await wrapper.findAll('button').find((b) => b.text() === 'Cancel')!.trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
