import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CategoryFilterBar from '../CategoryFilterBar.vue';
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
  mount(CategoryFilterBar, {
    props: {
      search: '',
      parentId: '',
      isActive: '',
      parentOptions: [],
      ...props,
    },
  });

describe('CategoryFilterBar.vue', () => {
  // =========================================================================
  // RENDERING
  // =========================================================================
  it('renders the search input with its current value', () => {
    const wrapper = mountBar({ search: 'coffee' });

    const input = wrapper.find('input[type="text"]');
    expect((input.element as HTMLInputElement).value).toBe('coffee');
    expect(input.attributes('aria-label')).toBe('Search menu categories');
  });

  it('renders one option per parent category', () => {
    const wrapper = mountBar({
      parentOptions: [category(), category({ id: 2, name: 'Drink' })],
    });

    const parentSelect = wrapper.find('select[aria-label="Filter by parent category"]');
    const labels = parentSelect.findAll('option').map((o) => o.text());

    expect(labels).toEqual(['All parents', 'Food', 'Drink']);
  });

  it('marks the selected parent and status from props', () => {
    const wrapper = mountBar({
      parentId: '2',
      isActive: 'false',
      parentOptions: [category(), category({ id: 2, name: 'Drink' })],
    });

    const parentSelect = wrapper.find<HTMLSelectElement>(
      'select[aria-label="Filter by parent category"]',
    );
    const statusSelect = wrapper.find<HTMLSelectElement>('select[aria-label="Filter by status"]');

    expect(parentSelect.element.value).toBe('2');
    expect(statusSelect.element.value).toBe('false');
  });

  // =========================================================================
  // EMITS
  // =========================================================================
  it('emits update:search while typing', async () => {
    const wrapper = mountBar();

    await wrapper.find('input[type="text"]').setValue('tea');

    expect(wrapper.emitted('update:search')).toEqual([['tea']]);
  });

  it('emits update:parentId as a string', async () => {
    const wrapper = mountBar({ parentOptions: [category({ id: 3 })] });

    await wrapper
      .find('select[aria-label="Filter by parent category"]')
      .setValue('3');

    expect(wrapper.emitted('update:parentId')).toEqual([['3']]);
  });

  it('emits an empty parentId when "All parents" is picked', async () => {
    const wrapper = mountBar({ parentId: '3', parentOptions: [category({ id: 3 })] });

    await wrapper
      .find('select[aria-label="Filter by parent category"]')
      .setValue('');

    expect(wrapper.emitted('update:parentId')).toEqual([['']]);
  });

  it('emits update:isActive for active, inactive and all', async () => {
    const wrapper = mountBar();
    const status = wrapper.find('select[aria-label="Filter by status"]');

    await status.setValue('true');
    await status.setValue('false');
    await status.setValue('');

    expect(wrapper.emitted('update:isActive')).toEqual([['true'], ['false'], ['']]);
  });

  it('does not emit on mount', () => {
    const wrapper = mountBar();

    expect(wrapper.emitted()).toEqual({});
  });
});
