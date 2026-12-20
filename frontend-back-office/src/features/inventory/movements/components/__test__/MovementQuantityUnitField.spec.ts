import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementQuantityUnitField from '../MovementQuantityUnitField.vue';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';

const unit = (overrides: Partial<MaterialUnitOption> = {}): MaterialUnitOption => ({
  id: 1,
  code: 'KG',
  name: 'Kilogram',
  dimension: 'mass',
  is_active: true,
  is_base_unit: false,
  is_default_purchase_unit: false,
  is_default_recipe_unit: false,
  factor_to_base: '1',
  ...overrides,
});

const units = [
  unit({ id: 1, code: 'KG', is_base_unit: true }),
  unit({ id: 2, code: 'KARTON', factor_to_base: '12' }),
];

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(MovementQuantityUnitField, {
    props: {
      quantity: '',
      unitId: '',
      units,
      baseUnit: units[0]!,
      unitsLoading: false,
      unitsError: null,
      isAdjustment: false,
      errors: {},
      ...props,
    },
  });

describe('MovementQuantityUnitField', () => {
  it('merender input jumlah dan select satuan', () => {
    const wrapper = createWrapper();

    expect(wrapper.find('input[inputmode="decimal"]').exists()).toBe(true);
    expect(wrapper.find('select').exists()).toBe(true);
  });

  it('menampilkan konversi satuan terpilih ke satuan dasar', () => {
    const wrapper = createWrapper({ unitId: 2 });

    expect(wrapper.text()).toContain('1 KARTON = 12 KG');
  });

  it('menandai satuan dasar', () => {
    const wrapper = createWrapper({ unitId: 1 });

    expect(wrapper.text()).toContain('KG adalah satuan dasar bahan.');
  });

  it('menampilkan pesan saat bahan belum dipilih', () => {
    const wrapper = createWrapper({ units: [], baseUnit: null });

    expect(wrapper.text()).toContain('Pilih bahan dulu untuk memuat satuan.');
  });

  it('menonaktifkan select satuan saat bahan belum punya satuan dasar', () => {
    const wrapper = createWrapper({ baseUnit: null });

    expect(wrapper.find('select').attributes('disabled')).toBeDefined();
    expect(wrapper.text()).toContain('Bahan belum punya satuan dasar');
  });

  it('menampilkan error satuan dari props unitsError', () => {
    const wrapper = createWrapper({ unitsError: 'Gagal memuat satuan.' });

    expect(wrapper.text()).toContain('Gagal memuat satuan.');
  });

  it('memancarkan nilai jumlah apa adanya', async () => {
    const wrapper = createWrapper();
    await wrapper.find('input[inputmode="decimal"]').setValue('12,5');

    expect(wrapper.emitted('update:quantity')).toContainEqual(['12,5']);
  });

  it('menolak input non-numerik', async () => {
    const wrapper = createWrapper();
    await wrapper.find('input[inputmode="decimal"]').setValue('abc');

    expect(wrapper.emitted('update:quantity')).toBeUndefined();
  });

  it('menolak jumlah negatif kecuali penyesuaian', async () => {
    const wrapper = createWrapper();
    await wrapper.find('input[inputmode="decimal"]').setValue('-3');
    expect(wrapper.emitted('update:quantity')).toBeUndefined();

    const adjustment = createWrapper({ isAdjustment: true });
    await adjustment.find('input[inputmode="decimal"]').setValue('-3');
    expect(adjustment.emitted('update:quantity')).toContainEqual(['-3']);
  });

  it('memancarkan id satuan sebagai angka', async () => {
    const wrapper = createWrapper();
    await wrapper.find('select').setValue('2');

    expect(wrapper.emitted('update:unitId')).toContainEqual([2]);
  });

  it('menonaktifkan select selama satuan dimuat', () => {
    const wrapper = createWrapper({ unitsLoading: true });

    expect(wrapper.find('select').attributes('disabled')).toBeDefined();
  });

  it('menampilkan error jumlah dan satuan', () => {
    const wrapper = createWrapper({
      errors: {
        input_qty: ['Jumlah tidak valid'],
        input_unit_id: ['Satuan tidak valid'],
      },
    });

    expect(wrapper.text()).toContain('Jumlah tidak valid');
    expect(wrapper.text()).toContain('Satuan tidak valid');
  });
});
