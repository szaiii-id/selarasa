import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecipeReadonlyLines from '../RecipeReadonlyLines.vue';
import type { RecipeDetailItem } from '../../types/recipe';

const item: RecipeDetailItem = {
  raw_material_id: 1,
  raw_material_name: 'Beras',
  raw_material_sku: 'BERAS-01',
  input_unit_id: 5,
  input_unit_code: 'KG',
  net_qty: '1.5000',
  base_unit_code: 'G',
  net_qty_base: '1500.0000',
  yield_percent: '95.00',
  gross_qty_base: '1578.9474',
  conversion_path: '1 KG = 1000 G',
};

describe('RecipeReadonlyLines.vue', () => {
  it('renders the composition without any cost field', () => {
    const wrapper = mount(RecipeReadonlyLines, { props: { items: [item] } });

    expect(wrapper.text()).toContain('Beras');
    expect(wrapper.text()).toContain('BERAS-01');
    expect(wrapper.text()).toContain('1,5 KG');
    expect(wrapper.text()).toContain('1.500 G');
    expect(wrapper.text()).toContain('95,00%');
    expect(wrapper.text()).toContain('1.578,9474 G');
    expect(wrapper.text()).toContain('1 KG = 1000 G');
    expect(wrapper.text()).not.toContain('Rp');
    expect(wrapper.text()).not.toContain('HPP');
  });

  it('shows an empty state', () => {
    const wrapper = mount(RecipeReadonlyLines, { props: { items: [] } });

    expect(wrapper.text()).toContain('Belum ada bahan');
  });
});
