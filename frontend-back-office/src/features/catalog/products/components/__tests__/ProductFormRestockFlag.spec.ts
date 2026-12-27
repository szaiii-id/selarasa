import { describe, expect, it } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ProductFormModal from '../ProductFormModal.vue';

const categories = [
  {
    id: 3,
    parent_id: null,
    name: 'Retail',
    slug: 'retail',
    sort_order: 0,
    is_active: true,
    created_at: null,
    updated_at: null,
  },
];

describe('ProductFormModal allow_restock_on_refund', () => {
  it('renders the opt-in toggle off by default and submits true when enabled', async () => {
    const wrapper = mount(ProductFormModal, {
      props: {
        isOpen: true,
        isLoading: false,
        productToEdit: null,
        categoryOptions: categories,
        errors: {},
        generalError: null,
      },
      global: { stubs: { Teleport: true, Transition: false } },
    });
    await flushPromises();

    const toggle = wrapper.find('[data-testid="product-allow-restock"]');
    expect((toggle.element as HTMLInputElement).checked).toBe(false);
    expect(wrapper.text()).toContain('Boleh Restock Saat Refund');

    await wrapper.find('#product-name').setValue('Air Mineral');
    await wrapper.find('#product-sku').setValue('AIR-01');
    await wrapper.find('#product-category').setValue('3');
    await wrapper.find('#product-default-price').setValue('5000');
    await toggle.setValue(true);
    await wrapper.find('form').trigger('submit.prevent');
    await flushPromises();

    const submission = wrapper.emitted('submit')?.[0]?.[0] as { payload: { allow_restock_on_refund: boolean } };
    expect(submission.payload.allow_restock_on_refund).toBe(true);
  });
});
