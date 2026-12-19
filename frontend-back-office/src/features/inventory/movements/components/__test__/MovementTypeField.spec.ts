import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementTypeField from '../MovementTypeField.vue';

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(MovementTypeField, {
    props: {
      movementType: '',
      errors: {},
      ...props,
    },
  });

describe('MovementTypeField', () => {
  it('merender tiga tombol kategori dengan aria-pressed', () => {
    const wrapper = createWrapper();
    const buttons = wrapper.findAll('button');

    expect(buttons.map((button) => button.text())).toEqual([
      'Masuk',
      'Keluar',
      'Penyesuaian',
    ]);
    buttons.forEach((button) => expect(button.attributes('aria-pressed')).toBe('false'));
  });

  it('memilih PURCHASE_IN saat kategori Masuk diklik', async () => {
    const wrapper = createWrapper();
    await wrapper.findAll('button')[0]!.trigger('click');

    expect(wrapper.emitted('update:movementType')).toEqual([['PURCHASE_IN']]);
  });

  it('memilih OUT saat kategori Keluar diklik', async () => {
    const wrapper = createWrapper();
    await wrapper.findAll('button')[1]!.trigger('click');

    expect(wrapper.emitted('update:movementType')).toEqual([['OUT']]);
  });

  it('menandai kategori aktif dan menampilkan sub-jenis', () => {
    const wrapper = createWrapper({ movementType: 'PURCHASE_IN' });

    expect(wrapper.findAll('button')[0]!.attributes('aria-pressed')).toBe('true');
    expect(wrapper.find('select').exists()).toBe(true);
    expect(wrapper.findAll('select option').map((option) => option.text())).toEqual([
      'Pembelian',
      'Bonus Masuk',
      'Stock In',
    ]);
  });

  it('memancarkan sub-jenis saat select berubah', async () => {
    const wrapper = createWrapper({ movementType: 'PURCHASE_IN' });

    await wrapper.find('select').setValue('BONUS_IN');

    expect(wrapper.emitted('update:movementType')).toContainEqual(['BONUS_IN']);
  });

  it('tidak mengubah tipe saat kategori yang sama diklik ulang', async () => {
    const wrapper = createWrapper({ movementType: 'BONUS_IN' });

    await wrapper.findAll('button')[0]!.trigger('click');

    expect(wrapper.emitted('update:movementType')).toBeUndefined();
  });

  it('menampilkan deskripsi tipe aktif', () => {
    const wrapper = createWrapper({ movementType: 'WASTE_OUT' });

    expect(wrapper.text()).toContain('Stok rusak, kedaluwarsa, atau terbuang');
  });

  it('menampilkan error movement_type', () => {
    const wrapper = createWrapper({ errors: { movement_type: ['Tipe wajib diisi'] } });

    expect(wrapper.text()).toContain('Tipe wajib diisi');
  });
});
