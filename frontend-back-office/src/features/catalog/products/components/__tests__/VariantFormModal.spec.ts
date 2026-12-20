import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import VariantFormModal from '../VariantFormModal.vue';
import type { ProductVariant } from '@/features/catalog/products/types/product';

const variant = (overrides: Partial<ProductVariant> = {}): ProductVariant => ({
  id: 9,
  product_id: 4,
  name: 'Large',
  sku: 'NASI-LARGE',
  default_price: '30000.00',
  is_default: false,
  is_active: true,
  effectively_available: true,
  outlet_settings: [],
  sort_order: 2,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(VariantFormModal, {
    props: {
      isOpen: true,
      isLoading: false,
      variantToEdit: null,
      canWrite: true,
      errors: {},
      generalError: null,
      ...props,
    },
    global: { stubs: { Teleport: true, Transition: false } },
  });

describe('VariantFormModal.vue', () => {
  // =========================================================================
  // MODES
  // =========================================================================
  it('hides the template price from read-only roles', () => {
    const wrapper = mountModal({ canWrite: false });

    expect(wrapper.find('#variant-price').exists()).toBe(false);
  });

  it('prefills the form when editing', () => {
    const wrapper = mountModal({ variantToEdit: variant() });

    expect(wrapper.find<HTMLInputElement>('#variant-name').element.value).toBe('Large');
    expect(wrapper.find<HTMLInputElement>('#variant-sku').element.value).toBe('NASI-LARGE');
    expect(wrapper.find<HTMLInputElement>('#variant-price').element.value).toBe('30000.00');
    expect(wrapper.find<HTMLInputElement>('#variant-sort').element.value).toBe('2');
  });

  // =========================================================================
  // PAYLOAD
  // =========================================================================
  it('requires a template price on create', async () => {
    const wrapper = mountModal();

    await wrapper.find('#variant-name').setValue('Jumbo');
    await wrapper.find('#variant-sku').setValue('NASI-JUMBO');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')).toBeUndefined();
  });

  it('emits a normalized decimal price on create', async () => {
    const wrapper = mountModal();

    await wrapper.find('#variant-name').setValue(' Jumbo ');
    await wrapper.find('#variant-sku').setValue(' nasi-jumbo ');
    await wrapper.find('#variant-price').setValue('30.000');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')).toEqual([
      [
        {
          name: 'Jumbo',
          sku: 'NASI-JUMBO',
          default_price: '30000.00',
          is_active: true,
          sort_order: 0,
        },
      ],
    ]);
  });

  it('omits an empty price when editing', async () => {
    const wrapper = mountModal({ variantToEdit: variant() });

    await wrapper.find('#variant-price').setValue('');
    await wrapper.find('form').trigger('submit');

    const [payload] = wrapper.emitted('submit')![0] as [Record<string, unknown>];
    expect(payload).not.toHaveProperty('default_price');
    expect(payload).toMatchObject({ name: 'Large', sku: 'NASI-LARGE', is_active: true });
  });

  it('blocks an invalid price instead of truncating it', async () => {
    const wrapper = mountModal();

    await wrapper.find('#variant-name').setValue('Jumbo');
    await wrapper.find('#variant-sku').setValue('NASI-JUMBO');
    await wrapper.find('#variant-price').setValue('10.9999');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')).toBeUndefined();
    expect(wrapper.text()).toContain('Enter an amount with at most two decimals.');
  });

  // =========================================================================
  // ERRORS
  // =========================================================================
  it('renders field errors from the backend (422)', () => {
    const wrapper = mountModal({
      errors: { sku: ['This variant SKU is already in use.'] },
    });

    expect(wrapper.text()).toContain('This variant SKU is already in use.');
  });

  it('renders a 409 conflict as an alert', () => {
    const wrapper = mountModal({
      generalError: 'The default variant cannot be removed or deactivated.',
    });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.exists()).toBe(true);
    expect(alert.text()).toContain('default variant');
  });

  it('closes on cancel', async () => {
    const wrapper = mountModal();

    await wrapper.findAll('button').find((b) => b.text() === 'Cancel')!.trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
