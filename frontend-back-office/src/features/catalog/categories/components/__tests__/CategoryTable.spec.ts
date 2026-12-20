import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CategoryTable from '../CategoryTable.vue';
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

const mountTable = (props: Record<string, unknown> = {}) =>
  mount(CategoryTable, {
    props: {
      categories: [],
      isLoading: false,
      errorMessage: null,
      canWrite: true,
      ...props,
    },
  });

describe('CategoryTable.vue', () => {
  // =========================================================================
  // STATES
  // =========================================================================
  it('shows the loading state while the first page is pending', () => {
    const wrapper = mountTable({ isLoading: true });

    expect(wrapper.text()).toContain('Loading menu categories…');
    expect(wrapper.find('table').exists()).toBe(false);
  });

  it('keeps the table visible while a loaded page refreshes', () => {
    const wrapper = mountTable({ isLoading: true, categories: [category()] });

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

    expect(wrapper.text()).toContain('No menu categories yet');
  });

  // =========================================================================
  // TREE RENDERING
  // =========================================================================
  it('renders a parent before its child even when the API lists the child first', () => {
    const wrapper = mountTable({
      categories: [
        category({ id: 2, name: 'Coffee', parent_id: 1 }),
        category({ id: 1, name: 'Drink' }),
      ],
    });

    const names = wrapper.findAll('tbody tr').map((row) => row.text());

    expect(names).toHaveLength(2);
    expect(names[0]).toContain('Drink');
    expect(names[1]).toContain('Coffee');
  });

  it('marks the depth of each row (parent 0, subcategory 1)', () => {
    const wrapper = mountTable({
      categories: [
        category({ id: 2, name: 'Coffee', parent_id: 1 }),
        category({ id: 1, name: 'Drink' }),
      ],
    });

    const rows = wrapper.findAll('tbody tr');
    expect(rows[0].attributes('data-depth')).toBe('0');
    expect(rows[1].attributes('data-depth')).toBe('1');
  });

  it('labels a subcategory whose parent is on another page', () => {
    const wrapper = mountTable({
      categories: [category({ id: 9, name: 'Latte', parent_id: 123 })],
    });

    const row = wrapper.find('tbody tr');
    expect(row.attributes('data-depth')).toBe('1');
    expect(row.text()).toContain('Subcategory');
  });

  it('keeps every row exactly once', () => {
    const wrapper = mountTable({
      categories: [
        category({ id: 1, name: 'Drink' }),
        category({ id: 2, name: 'Coffee', parent_id: 1 }),
        category({ id: 3, name: 'Food' }),
      ],
    });

    expect(wrapper.findAll('tbody tr')).toHaveLength(3);
  });

  // =========================================================================
  // CELLS
  // =========================================================================
  it('renders the slug, sort order and status badge', () => {
    const wrapper = mountTable({
      categories: [
        category({ name: 'Traditional Drink', slug: 'traditional-drink', sort_order: 4 }),
      ],
    });

    expect(wrapper.text()).toContain('Traditional Drink');
    expect(wrapper.text()).toContain('traditional-drink');
    expect(wrapper.text()).toContain('4');
    expect(wrapper.text()).toContain('Active');
  });

  it('marks inactive categories', () => {
    const wrapper = mountTable({ categories: [category({ is_active: false })] });

    expect(wrapper.text()).toContain('Inactive');
  });

  // =========================================================================
  // ACTIONS
  // =========================================================================
  it('emits edit and delete with the row payload', async () => {
    const row = category({ id: 5, name: 'Snack' });
    const wrapper = mountTable({ categories: [row] });

    const buttons = wrapper.findAll('tbody button');
    await buttons.find((b) => b.text().includes('Edit'))!.trigger('click');
    await buttons.find((b) => b.text().includes('Delete'))!.trigger('click');

    expect(wrapper.emitted('edit')).toEqual([[row]]);
    expect(wrapper.emitted('delete')).toEqual([[row]]);
  });

  it('hides every write action for read-only roles', () => {
    const wrapper = mountTable({ categories: [category()], canWrite: false });

    expect(wrapper.find('tbody button').exists()).toBe(false);
    expect(wrapper.findAll('thead th').map((th) => th.text())).not.toContain('Actions');
  });
});
