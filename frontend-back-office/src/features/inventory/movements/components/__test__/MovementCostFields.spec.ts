import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementCostFields from '../MovementCostFields.vue';

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(MovementCostFields, {
    props: {
      costInputMode: 'total',
      grossTotalCost: '',
      unitCost: '',
      discountAmount: '',
      allocatedExtraCost: '',
      inputUnitCode: 'KARTON',
      errors: {},
      ...props,
    },
  });

describe('MovementCostFields', () => {
  it('menampilkan toggle mode dengan aria-pressed sesuai mode aktif', () => {
    const wrapper = createWrapper();
    const buttons = wrapper.findAll('button').slice(0, 2);

    expect(buttons[0]!.attributes('aria-pressed')).toBe('true');
    expect(buttons[1]!.attributes('aria-pressed')).toBe('false');
  });

  it('memancarkan perubahan mode', async () => {
    const wrapper = createWrapper();
    await wrapper.findAll('button')[1]!.trigger('click');

    expect(wrapper.emitted('update:costInputMode')).toEqual([['per_unit']]);
  });

  it('mode total: label dan input total nota', () => {
    const wrapper = createWrapper();

    expect(wrapper.text()).toContain('Total nota (Rp)');
    const input = wrapper.find('input');
    expect(input.attributes('inputmode')).toBe('decimal');
  });

  it('mode total: memancarkan gross total', async () => {
    const wrapper = createWrapper();
    await wrapper.find('input').setValue('250000');

    expect(wrapper.emitted('update:grossTotalCost')).toContainEqual(['250000']);
  });

  it('mode per unit: label memakai satuan input dan memancarkan unit cost', async () => {
    const wrapper = createWrapper({ costInputMode: 'per_unit' });
    await wrapper.find('input').setValue('12500');

    expect(wrapper.text()).toContain('Harga per KARTON (Rp)');
    expect(wrapper.emitted('update:unitCost')).toContainEqual(['12500']);
  });

  it('menampilkan hint rupiah dari nilai yang diketik', () => {
    const wrapper = createWrapper({ grossTotalCost: '250000' });

    expect(wrapper.text()).toContain('Rp 250.000');
  });

  it('menolak input non-numerik', async () => {
    const wrapper = createWrapper();
    await wrapper.find('input').setValue('abc');

    expect(wrapper.emitted('update:grossTotalCost')).toBeUndefined();
  });

  it('accordion diskon/ongkir: aria-expanded dan panel tersembunyi awalnya', async () => {
    const wrapper = createWrapper();
    const toggle = wrapper.findAll('button').find((button) => button.text().includes('Diskon'))!;

    expect(toggle.attributes('aria-expanded')).toBe('false');
    const panel = wrapper.find('[id]');
    expect(panel.exists()).toBe(true);

    await toggle.trigger('click');
    expect(toggle.attributes('aria-expanded')).toBe('true');
  });

  it('memancarkan diskon dan biaya tambahan', async () => {
    const wrapper = createWrapper();
    const toggle = wrapper.findAll('button').find((button) => button.text().includes('Diskon'))!;
    await toggle.trigger('click');

    const inputs = wrapper.findAll('input');
    await inputs[1]!.setValue('5000');
    await inputs[2]!.setValue('2000');

    expect(wrapper.emitted('update:discountAmount')).toContainEqual(['5000']);
    expect(wrapper.emitted('update:allocatedExtraCost')).toContainEqual(['2000']);
  });

  it('accordion otomatis terbuka bila diskon/ongkir sudah terisi', () => {
    const wrapper = createWrapper({ discountAmount: '1000' });
    const toggle = wrapper.findAll('button').find((button) => button.text().includes('Diskon'))!;

    expect(toggle.attributes('aria-expanded')).toBe('true');
  });

  it('menampilkan error biaya', () => {
    const wrapper = createWrapper({
      errors: {
        gross_total_cost: ['Total nota wajib diisi'],
        discount_amount: ['Diskon tidak valid'],
      },
    });

    expect(wrapper.text()).toContain('Total nota wajib diisi');
    expect(wrapper.text()).toContain('Diskon tidak valid');
  });
});
