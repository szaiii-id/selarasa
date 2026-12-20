import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecipeFilterBar from '../RecipeFilterBar.vue';
import type { ProductCategory } from '@/features/catalog/categories/types/productCategory';

const category = (overrides: Partial<ProductCategory> = {}): ProductCategory => ({
  id: 1,
  parent_id: null,
  name: 'Makanan',
  slug: 'makanan',
  sort_order: 0,
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountBar = (props: Record<string, unknown> = {}) =>
  mount(RecipeFilterBar, {
    props: {
      search: '',
      categoryId: '',
      stockMode: '',
      isActive: '',
      hasRecipe: '',
      costStatus: '',
      marginStatus: '',
      categoryOptions: [],
      canViewFinancials: true,
      ...props,
    },
  });

describe('RecipeFilterBar.vue', () => {
  it('renders the search input and every select for financial roles', () => {
    const wrapper = mountBar();

    expect(wrapper.find('input[type="text"]').attributes('aria-label')).toBe(
      'Cari produk, varian, atau SKU',
    );
    expect(wrapper.findAll('select')).toHaveLength(6);
    expect(wrapper.find('select[aria-label="Filter berdasarkan status HPP"]').exists()).toBe(true);
    expect(wrapper.find('select[aria-label="Filter berdasarkan status margin"]').exists()).toBe(true);
  });

  it('hides the financial selects for inventory', () => {
    const wrapper = mountBar({ canViewFinancials: false });

    expect(wrapper.findAll('select')).toHaveLength(4);
    expect(wrapper.find('select[aria-label="Filter berdasarkan status HPP"]').exists()).toBe(false);
    expect(wrapper.find('select[aria-label="Filter berdasarkan status margin"]').exists()).toBe(false);
  });

  it('lists the categories, marking subcategories', () => {
    const wrapper = mountBar({
      categoryOptions: [category(), category({ id: 2, name: 'Kopi', parent_id: 1 })],
    });

    const labels = wrapper
      .find('select[aria-label="Filter berdasarkan kategori"]')
      .findAll('option')
      .map((option) => option.text());

    expect(labels).toEqual(['Semua kategori', 'Makanan', '↳ Kopi']);
  });

  it('reflects the selected values from props', () => {
    const wrapper = mountBar({
      categoryId: '2',
      stockMode: 'direct',
      isActive: 'false',
      hasRecipe: 'true',
      costStatus: 'incomplete',
      marginStatus: 'negative',
      categoryOptions: [category({ id: 2, name: 'Minuman' })],
    });

    const value = (label: string) =>
      wrapper.find<HTMLSelectElement>(`select[aria-label="${label}"]`).element.value;

    expect(value('Filter berdasarkan kategori')).toBe('2');
    expect(value('Filter berdasarkan mode stok')).toBe('direct');
    expect(value('Filter berdasarkan status varian')).toBe('false');
    expect(value('Filter berdasarkan ketersediaan resep')).toBe('true');
    expect(value('Filter berdasarkan status HPP')).toBe('incomplete');
    expect(value('Filter berdasarkan status margin')).toBe('negative');
  });

  it('emits every change as a string', async () => {
    const wrapper = mountBar({ categoryOptions: [category({ id: 3 })] });

    await wrapper.find('input[type="text"]').setValue('nasi');
    await wrapper.find('select[aria-label="Filter berdasarkan kategori"]').setValue('3');
    await wrapper.find('select[aria-label="Filter berdasarkan mode stok"]').setValue('none');
    await wrapper.find('select[aria-label="Filter berdasarkan status varian"]').setValue('true');
    await wrapper.find('select[aria-label="Filter berdasarkan ketersediaan resep"]').setValue('false');
    await wrapper.find('select[aria-label="Filter berdasarkan status HPP"]').setValue('complete');
    await wrapper.find('select[aria-label="Filter berdasarkan status margin"]').setValue('healthy');

    expect(wrapper.emitted('update:search')).toEqual([['nasi']]);
    expect(wrapper.emitted('update:categoryId')).toEqual([['3']]);
    expect(wrapper.emitted('update:stockMode')).toEqual([['none']]);
    expect(wrapper.emitted('update:isActive')).toEqual([['true']]);
    expect(wrapper.emitted('update:hasRecipe')).toEqual([['false']]);
    expect(wrapper.emitted('update:costStatus')).toEqual([['complete']]);
    expect(wrapper.emitted('update:marginStatus')).toEqual([['healthy']]);
  });
});
