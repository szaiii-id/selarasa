import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ProductFilterBar from '../ProductFilterBar.vue';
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

const mountBar = (props: Record<string, unknown> = {}) =>
  mount(ProductFilterBar, {
    props: {
      search: '',
      categoryId: '',
      stockMode: '',
      isActive: '',
      isAvailable: '',
      categoryOptions: [],
      ...props,
    },
  });

describe('ProductFilterBar.vue', () => {
  it('renders the search input with its current value', () => {
    const wrapper = mountBar({ search: 'nasi' });

    const input = wrapper.find('input[type="text"]');
    expect((input.element as HTMLInputElement).value).toBe('nasi');
    expect(input.attributes('aria-label')).toBe('Search menu products');
  });

  it('renders every category, marking subcategories', () => {
    const wrapper = mountBar({
      categoryOptions: [category(), category({ id: 2, name: 'Coffee', parent_id: 1 })],
    });

    const select = wrapper.find('select[aria-label="Filter by category"]');
    const labels = select.findAll('option').map((o) => o.text());

    expect(labels).toEqual(['All categories', 'Food', '↳ Coffee']);
  });

  it('offers the three stock modes and both availability states', () => {
    const wrapper = mountBar();

    expect(
      wrapper.find('select[aria-label="Filter by stock mode"]').findAll('option').map((o) => o.text()),
    ).toEqual(['All stock modes', 'Recipe', 'Direct', 'None']);

    expect(
      wrapper
        .find('select[aria-label="Filter by availability"]')
        .findAll('option')
        .map((o) => o.text()),
    ).toEqual(['All availability', 'Available', 'Sold out']);
  });

  it('marks the selected values from props', () => {
    const wrapper = mountBar({
      categoryId: '2',
      stockMode: 'direct',
      isActive: 'false',
      isAvailable: 'true',
      categoryOptions: [category({ id: 2, name: 'Drink' })],
    });

    expect(
      wrapper.find<HTMLSelectElement>('select[aria-label="Filter by category"]').element.value,
    ).toBe('2');
    expect(
      wrapper.find<HTMLSelectElement>('select[aria-label="Filter by stock mode"]').element.value,
    ).toBe('direct');
    expect(
      wrapper.find<HTMLSelectElement>('select[aria-label="Filter by status"]').element.value,
    ).toBe('false');
    expect(
      wrapper.find<HTMLSelectElement>('select[aria-label="Filter by availability"]').element.value,
    ).toBe('true');
  });

  it('emits every filter change as a string', async () => {
    const wrapper = mountBar({ categoryOptions: [category({ id: 3 })] });

    await wrapper.find('input[type="text"]').setValue('tea');
    await wrapper.find('select[aria-label="Filter by category"]').setValue('3');
    await wrapper.find('select[aria-label="Filter by stock mode"]').setValue('none');
    await wrapper.find('select[aria-label="Filter by status"]').setValue('true');
    await wrapper.find('select[aria-label="Filter by availability"]').setValue('false');

    expect(wrapper.emitted('update:search')).toEqual([['tea']]);
    expect(wrapper.emitted('update:categoryId')).toEqual([['3']]);
    expect(wrapper.emitted('update:stockMode')).toEqual([['none']]);
    expect(wrapper.emitted('update:isActive')).toEqual([['true']]);
    expect(wrapper.emitted('update:isAvailable')).toEqual([['false']]);
  });

  it('does not emit on mount', () => {
    const wrapper = mountBar();

    expect(wrapper.emitted()).toEqual({});
  });
});
