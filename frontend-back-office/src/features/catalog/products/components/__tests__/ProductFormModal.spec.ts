import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ProductFormModal from '../ProductFormModal.vue';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';
import type { Product } from '@/features/catalog/products/types/product';

const category = (overrides: Partial<ProductCategory> = {}): ProductCategory => ({
  id: 1,
  parent_id: null,
  name: 'Food',
  slug: 'food',
  sort_order: 0,
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const product = (overrides: Partial<Product> = {}): Product => ({
  id: 7,
  category_id: 1,
  name: 'Nasi Goreng',
  sku: 'NASI-01',
  stock_mode: 'recipe',
  is_taxable: true,
  is_service_chargeable: true,
  is_active: true,
  effectively_available: true,
  sort_order: 3,
  description: 'Dengan telur',
  image_url: null,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const categoryOptions = [
  category({ id: 1, name: 'Food' }),
  category({ id: 2, name: 'Old Menu', is_active: false }),
  category({ id: 3, name: 'Coffee', parent_id: 1 }),
];

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(ProductFormModal, {
    props: {
      isOpen: true,
      isLoading: false,
      productToEdit: null,
      categoryOptions,
      errors: {},
      generalError: null,
      ...props,
    },
    global: { stubs: { Teleport: true, Transition: false } },
  });

const categorySelect = (wrapper: ReturnType<typeof mountModal>) =>
  wrapper.find<HTMLSelectElement>('#product-category');

const fillRequired = async (wrapper: ReturnType<typeof mountModal>) => {
  await wrapper.find('#product-name').setValue('Nasi Goreng');
  await wrapper.find('#product-sku').setValue('nasi-01');
  await categorySelect(wrapper).setValue('1');
};

describe('ProductFormModal.vue', () => {
  // =========================================================================
  // CATEGORY DROPDOWN
  // =========================================================================
  it('offers active categories only', () => {
    const wrapper = mountModal();

    const labels = categorySelect(wrapper).findAll('option').map((o) => o.text());

    expect(labels).toEqual(['Select a category', 'Food', '↳ Coffee']);
    expect(labels).not.toContain('Old Menu');
  });

  it('keeps the current category visible when editing an inactive one', () => {
    const wrapper = mountModal({ productToEdit: product({ category_id: 2 }) });

    const labels = categorySelect(wrapper).findAll('option').map((o) => o.text());

    expect(labels).toContain('Old Menu');
  });

  // =========================================================================
  // CREATE / EDIT MODES
  // =========================================================================
  it('shows the default variant block only when creating', () => {
    expect(mountModal().find('#product-default-price').exists()).toBe(true);

    const editing = mountModal({ productToEdit: product() });
    expect(editing.find('#product-default-price').exists()).toBe(false);
    expect(editing.find('#product-default-variant-sku').exists()).toBe(false);
  });

  it('prefills the form when editing', () => {
    const wrapper = mountModal({ productToEdit: product() });

    expect(wrapper.find<HTMLInputElement>('#product-name').element.value).toBe('Nasi Goreng');
    expect(wrapper.find<HTMLInputElement>('#product-sku').element.value).toBe('NASI-01');
    expect(categorySelect(wrapper).element.value).toBe('1');
    expect(wrapper.find<HTMLTextAreaElement>('#product-description').element.value).toBe(
      'Dengan telur',
    );
    expect(wrapper.find<HTMLInputElement>('#product-sort').element.value).toBe('3');
  });

  it('shows the variants blocking a stock_mode change', () => {
    const wrapper = mountModal({
      productToEdit: product(),
      generalError: 'Mode stok tidak dapat diubah.',
      affectedVariants: [
        {
          product_id: 7,
          product_name: 'Nasi Goreng',
          variant_id: 10,
          variant_sku: 'NASI-01-REG',
          variant_name: 'Regular',
        },
      ],
    });

    expect(wrapper.text()).toContain('Mode stok tidak dapat diubah');
    expect(wrapper.text()).toContain('Nasi Goreng');
    expect(wrapper.text()).toContain('Regular');
    expect(wrapper.text()).toContain('NASI-01-REG');
  });

  // =========================================================================
  // PAYLOAD
  // =========================================================================
  it('requires a template price on create', async () => {
    const wrapper = mountModal();
    await fillRequired(wrapper);

    await wrapper.find('button[type="submit"]').trigger('submit');
    expect(wrapper.emitted('submit')).toBeUndefined();
  });

  it('emits a normalized decimal string for the template price', async () => {
    const wrapper = mountModal();
    await fillRequired(wrapper);
    await wrapper.find('#product-default-price').setValue('28.000');
    await wrapper.find('#product-default-variant-name').setValue('Regular');
    await wrapper.find('#product-default-variant-sku').setValue('nasi-reg');
    await wrapper.find('button[type="submit"]').trigger('submit');

    const [submission] = wrapper.emitted('submit')![0] as [
      { payload: Record<string, unknown>; imageFile: File | null; removeImage: boolean },
    ];

    expect(submission.payload).toMatchObject({
      category_id: 1,
      name: 'Nasi Goreng',
      sku: 'NASI-01',
      stock_mode: 'recipe',
      is_taxable: true,
      is_service_chargeable: true,
      is_active: true,
      sort_order: 0,
      description: null,
      default_price: '28000.00',
      default_variant_name: 'Regular',
      default_variant_sku: 'NASI-REG',
    });
    expect(submission.imageFile).toBeNull();
    expect(submission.removeImage).toBe(false);
  });

  it('does not send the default variant fields when editing', async () => {
    const wrapper = mountModal({ productToEdit: product() });

    await wrapper.find('button[type="submit"]').trigger('submit');

    const [submission] = wrapper.emitted('submit')![0] as [
      { payload: Record<string, unknown> },
    ];
    expect(submission.payload).not.toHaveProperty('default_price');
    expect(submission.payload).not.toHaveProperty('default_variant_sku');
  });

  // =========================================================================
  // IMAGE
  // =========================================================================
  it('rejects a wrong file type', async () => {
    const wrapper = mountModal();
    const input = wrapper.find('#product-image-input');

    Object.defineProperty(input.element, 'files', {
      value: [new File(['x'], 'doc.pdf', { type: 'application/pdf' })],
      configurable: true,
    });
    await input.trigger('change');

    expect(wrapper.text()).toContain('Use a JPG, PNG or WebP image.');
  });

  it('rejects an image over 2 MB', async () => {
    const wrapper = mountModal();
    const input = wrapper.find('#product-image-input');
    const file = new File(['x'], 'big.png', { type: 'image/png' });
    Object.defineProperty(file, 'size', { value: 3 * 1024 * 1024 });

    Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
    await input.trigger('change');

    expect(wrapper.text()).toContain('The image must be 2 MB or smaller.');
  });

  it('stages a valid image in the submission', async () => {
    const wrapper = mountModal();
    const input = wrapper.find('#product-image-input');
    const file = new File(['x'], 'foto.png', { type: 'image/png' });

    Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
    await input.trigger('change');

    await fillRequired(wrapper);
    await wrapper.find('#product-default-price').setValue('28000');
    await wrapper.find('button[type="submit"]').trigger('submit');

    const [submission] = wrapper.emitted('submit')![0] as [
      { imageFile: File | null },
    ];
    expect(submission.imageFile).toBe(file);
  });

  it('marks the existing photo for removal', async () => {
    const wrapper = mountModal({
      productToEdit: product({ image_url: 'http://cdn/products/a.png' }),
    });

    const remove = wrapper.findAll('button').find((b) => b.text() === 'Remove photo')!;
    await remove.trigger('click');
    await wrapper.find('button[type="submit"]').trigger('submit');

    const [submission] = wrapper.emitted('submit')![0] as [{ removeImage: boolean }];
    expect(submission.removeImage).toBe(true);
  });

  // =========================================================================
  // ERRORS
  // =========================================================================
  it('renders field errors from the backend (422)', () => {
    const wrapper = mountModal({
      errors: { sku: ['This SKU is already assigned to another product.'] },
    });

    expect(wrapper.text()).toContain('This SKU is already assigned to another product.');
    expect(wrapper.find('#product-sku').attributes('aria-invalid')).toBe('true');
  });

  it('renders a 409 conflict as an alert', () => {
    const wrapper = mountModal({
      generalError: 'Another request used the same variant SKU at the same time.',
    });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.exists()).toBe(true);
    expect(alert.text()).toContain('same variant SKU');
  });

  it('closes on cancel', async () => {
    const wrapper = mountModal();

    await wrapper.findAll('button').find((b) => b.text() === 'Cancel')!.trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
