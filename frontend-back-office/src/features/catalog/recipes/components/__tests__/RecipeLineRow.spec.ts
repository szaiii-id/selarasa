import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecipeLineRow from '../RecipeLineRow.vue';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import type { RecipeDetailItem, RecipeLineDraft } from '../../types/recipe';

const units: MaterialUnitOption[] = [
  {
    id: 5,
    code: 'KG',
    name: 'Kilogram',
    dimension: 'mass',
    is_active: true,
    is_base_unit: false,
    is_default_purchase_unit: false,
    is_default_recipe_unit: true,
    factor_to_base: '1000.0000',
  },
  {
    id: 6,
    code: 'G',
    name: 'Gram',
    dimension: 'mass',
    is_active: true,
    is_base_unit: true,
    is_default_purchase_unit: false,
    is_default_recipe_unit: false,
    factor_to_base: '1.0000',
  },
];

const previewItem: RecipeDetailItem = {
  raw_material_id: 1,
  raw_material_name: 'Beras',
  raw_material_sku: 'BERAS-01',
  input_unit_id: 5,
  input_unit_code: 'KG',
  net_qty: '1.5',
  base_unit_code: 'G',
  net_qty_base: '1500.0000',
  yield_percent: '100.00',
  gross_qty_base: '1500.0000',
  conversion_path: '1 KG = 1000 G',
  cost_available: true,
  wac_unit_cost: '12000.0000',
  line_hpp: '18000.00',
};

const line = (overrides: Partial<RecipeLineDraft> = {}): RecipeLineDraft => ({
  key: 'line-1',
  raw_material_id: 1,
  unit_id: 5,
  net_qty: '1,5',
  ...overrides,
});

const mountRow = (props: Record<string, unknown> = {}) =>
  mount(RecipeLineRow, {
    props: {
      line: line(),
      index: 0,
      count: 1,
      materialOptions: [
        { value: 1, label: 'Beras', sku: 'BERAS-01' },
        { value: 2, label: 'Gula', sku: 'GULA-01' },
      ],
      unitOptions: units,
      isLoadingUnits: false,
      unitError: null,
      previewItem,
      usedMaterialIds: [1],
      errors: [],
      ...props,
    },
  });

describe('RecipeLineRow.vue', () => {
  it('renders the preview yield, net, gross and conversion path', () => {
    const wrapper = mountRow();

    expect(wrapper.text()).toContain('100,00%');
    expect(wrapper.text()).toContain('1.500 G');
    expect(wrapper.text()).toContain('1 KG = 1000 G');
  });

  it('hides the preview block when no preview matches the line', () => {
    const wrapper = mountRow({ previewItem: null });

    expect(wrapper.text()).not.toContain('Konversi');
    expect(wrapper.text()).toContain('Pratinjau baris ini belum tersedia.');
  });

  it('keeps only unused materials selectable', () => {
    const wrapper = mountRow({ usedMaterialIds: [1, 2] });
    const options = wrapper.findAll('select')[0]!.findAll('option');

    // Placeholder plus the row's own material; Gula is used elsewhere.
    expect(options.map((option) => option.text())).toEqual([
      'Pilih bahan…',
      'Beras · BERAS-01',
    ]);
  });

  it('emits material, unit and quantity changes', async () => {
    const wrapper = mountRow();
    const [materialSelect, unitSelect] = wrapper.findAll('select');

    await materialSelect!.setValue('2');
    expect(wrapper.emitted('update:material')?.[0]).toEqual([2]);

    await unitSelect!.setValue('6');
    expect(wrapper.emitted('update:unit')?.[0]).toEqual([6]);

    await wrapper.find('input[inputmode="decimal"]').setValue('2,25');
    expect(wrapper.emitted('update:qty')?.[0]).toEqual(['2,25']);
  });

  it('flags a malformed quantity locally', () => {
    const wrapper = mountRow({ line: line({ net_qty: 'abc' }) });

    expect(wrapper.text()).toContain('Gunakan angka lebih dari 0 dengan maksimal 4 desimal.');
  });

  it('disables the move buttons at the edges and emits the rest', async () => {
    const wrapper = mountRow({ index: 1, count: 3 });
    const buttons = wrapper.findAll('button');

    expect(buttons[0]!.attributes('disabled')).toBeUndefined();
    expect(buttons[1]!.attributes('disabled')).toBeUndefined();

    await buttons[0]!.trigger('click');
    expect(wrapper.emitted('move-up')).toHaveLength(1);

    await buttons[1]!.trigger('click');
    expect(wrapper.emitted('move-down')).toHaveLength(1);

    await buttons[2]!.trigger('click');
    expect(wrapper.emitted('remove')).toHaveLength(1);
  });

  it('disables moving up on the first row and down on the last', () => {
    const wrapper = mountRow({ index: 0, count: 1 });
    const buttons = wrapper.findAll('button');

    expect(buttons[0]!.attributes('disabled')).toBeDefined();
    expect(buttons[1]!.attributes('disabled')).toBeDefined();
  });

  it('renders unit and field errors', () => {
    const wrapper = mountRow({
      unitError: 'Gagal memuat satuan bahan.',
      errors: ['Satuan tidak valid.'],
    });

    expect(wrapper.text()).toContain('Gagal memuat satuan bahan.');
    expect(wrapper.text()).toContain('Satuan tidak valid.');
  });
});
