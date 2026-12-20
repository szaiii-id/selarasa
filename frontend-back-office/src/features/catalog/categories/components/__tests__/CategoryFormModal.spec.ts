import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CategoryFormModal from '../CategoryFormModal.vue';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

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

const parentOptions = [
  category({ id: 1, name: 'Food' }),
  category({ id: 2, name: 'Coffee', parent_id: 1 }),
  category({ id: 3, name: 'Drink' }),
];

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(CategoryFormModal, {
    props: {
      isOpen: true,
      isLoading: false,
      categoryToEdit: null,
      parentOptions,
      errors: {},
      generalError: null,
      ...props,
    },
    global: { stubs: { Teleport: true, Transition: false } },
  });

const parentSelect = (wrapper: ReturnType<typeof mountModal>) =>
  wrapper.find<HTMLSelectElement>('select[aria-label="Parent category"]');

describe('CategoryFormModal.vue', () => {
  // =========================================================================
  // PARENT DROPDOWN GUARD
  // =========================================================================
  it('offers only level-0 categories as parents when creating', () => {
    const wrapper = mountModal();

    const labels = parentSelect(wrapper)
      .findAll('option')
      .map((o) => o.text());

    expect(labels).toEqual(['No parent (top level)', 'Food', 'Drink']);
    expect(labels).not.toContain('Coffee');
  });

  it('excludes the category itself from its parent options', () => {
    const wrapper = mountModal({ categoryToEdit: category({ id: 1, name: 'Food' }) });

    const labels = parentSelect(wrapper)
      .findAll('option')
      .map((o) => o.text());

    expect(labels).not.toContain('Food');
    expect(labels).toContain('Drink');
  });

  // =========================================================================
  // PREFILL / PAYLOAD
  // =========================================================================
  it('prefills the form when editing', () => {
    const wrapper = mountModal({
      categoryToEdit: category({
        id: 3,
        name: 'Drink',
        parent_id: 1,
        sort_order: 7,
        is_active: false,
      }),
    });

    expect(wrapper.find<HTMLInputElement>('input[type="text"]').element.value).toBe('Drink');
    expect(parentSelect(wrapper).element.value).toBe('1');
    expect(wrapper.find<HTMLInputElement>('input[type="number"]').element.value).toBe('7');
    expect(wrapper.find<HTMLInputElement>('input[type="checkbox"]').element.checked).toBe(false);
  });

  it('emits a normalized payload on create', async () => {
    const wrapper = mountModal();

    await wrapper.find('input[type="text"]').setValue('  Snack  ');
    await parentSelect(wrapper).setValue('1');
    await wrapper.find('input[type="number"]').setValue('3');
    await wrapper.find('button[type="submit"]').trigger('submit');

    expect(wrapper.emitted('submit')).toEqual([
      [{ name: 'Snack', parent_id: 1, sort_order: 3, is_active: true }],
    ]);
  });

  it('sends parent_id null when no parent is selected', async () => {
    const wrapper = mountModal();

    await wrapper.find('input[type="text"]').setValue('Snack');
    await wrapper.find('button[type="submit"]').trigger('submit');

    expect(wrapper.emitted('submit')![0]).toEqual([
      { name: 'Snack', parent_id: null, sort_order: 0, is_active: true },
    ]);
  });

  // =========================================================================
  // VALIDATION & ERROR DISPLAY
  // =========================================================================
  it('blocks submit while the name is empty', async () => {
    const wrapper = mountModal();

    await wrapper.find('button[type="submit"]').trigger('submit');

    expect(wrapper.emitted('submit')).toBeUndefined();
  });

  it('renders field errors from the backend (422)', () => {
    const wrapper = mountModal({
      errors: { parent_id: ['Categories can only be nested two levels deep.'] },
    });

    expect(wrapper.text()).toContain('Categories can only be nested two levels deep.');
    expect(parentSelect(wrapper).attributes('aria-invalid')).toBe('true');
  });

  it('renders a 409 conflict as an alert', () => {
    const wrapper = mountModal({
      generalError: 'Category Food still has subcategories. Move or delete them first.',
    });

    const alert = wrapper.find('[role="alert"]');
    expect(alert.exists()).toBe(true);
    expect(alert.text()).toContain('still has subcategories');
  });

  it('closes on cancel', async () => {
    const wrapper = mountModal();

    await wrapper.findAll('button').find((b) => b.text() === 'Cancel')!.trigger('click');

    expect(wrapper.emitted('close')).toHaveLength(1);
  });
});
