import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ConversionFormModal from '../ConversionFormModal.vue';
import type { Unit, UnitConversion } from '../../types/unit';

describe('ConversionFormModal.vue', () => {
  const KARTON: Unit = {
    id: 1,
    code: 'KARTON',
    name: 'Karton',
    dimension: 'packaging',
    is_active: true,
    created_at: null,
    updated_at: null,
  };
  const KOTAK: Unit = { ...KARTON, id: 2, code: 'KOTAK', name: 'Kotak' };
  const ML: Unit = { ...KARTON, id: 3, code: 'ML', name: 'Mililiter', dimension: 'volume' };

  const existing: UnitConversion = {
    id: 10,
    ingredient_id: null,
    scope: 'global',
    from_unit_id: KARTON.id,
    to_unit_id: KOTAK.id,
    multiplier: '12.0000',
    is_active: true,
    created_at: null,
    updated_at: null,
  };

  const createWrapper = (props: Record<string, unknown> = {}) =>
    mount(ConversionFormModal, {
      props: {
        isOpen: true,
        isLoading: false,
        scope: 'global',
        ingredient: null,
        conversionToEdit: null,
        units: [KARTON, KOTAK, ML],
        pool: [existing],
        baseUnitId: ML.id,
        errors: {},
        ...props,
      },
      global: {
        stubs: { Teleport: true, Transition: false },
      },
    });

  const fromSelect = (wrapper: ReturnType<typeof createWrapper>) => wrapper.findAll('select')[0]!;
  const toSelect = (wrapper: ReturnType<typeof createWrapper>) => wrapper.findAll('select')[1]!;
  const multiplierInput = (wrapper: ReturnType<typeof createWrapper>) =>
    wrapper.find('input[type="number"]');
  const submitButton = (wrapper: ReturnType<typeof createWrapper>) => {
    const buttons = wrapper.findAll('button');
    return buttons[buttons.length - 1]!;
  };

  const fillValid = async (wrapper: ReturnType<typeof createWrapper>) => {
    await fromSelect(wrapper).setValue(String(KARTON.id));
    await toSelect(wrapper).setValue(String(KOTAK.id));
    await multiplierInput(wrapper).setValue('12');
  };

  // =========================================================================
  // RENDERING
  // =========================================================================
  describe('Rendering', () => {
    it('tidak render saat isOpen=false', () => {
      expect(createWrapper({ isOpen: false }).find('[role="dialog"]').exists()).toBe(false);
    });

    it('scope global menampilkan penjelasan global', () => {
      const wrapper = createWrapper();

      expect(wrapper.text()).toContain('Global');
      expect(wrapper.text()).toContain('berlaku untuk semua bahan');
    });

    it('scope ingredient menampilkan nama bahan', () => {
      const wrapper = createWrapper({
        scope: 'ingredient',
        ingredient: { id: 7, name: 'Gula Aren' },
      });

      expect(wrapper.text()).toContain('Gula Aren');
    });
  });

  // =========================================================================
  // PREVIEW RANTAI
  // =========================================================================
  describe('Live preview rantai', () => {
    it('menampilkan bentuk langsung dan ekuivalen satuan dasar', async () => {
      const wrapper = createWrapper({
        pool: [existing, { ...existing, id: 11, from_unit_id: KOTAK.id, to_unit_id: ML.id, multiplier: '1000.0000' }],
      });

      await fillValid(wrapper);

      expect(wrapper.text()).toContain('1 KARTON = 12 KOTAK');
      expect(wrapper.text()).toContain('setara 12.000 ML');
    });

    it('menandai arah terbalik secara jelas', async () => {
      const wrapper = createWrapper();

      await fromSelect(wrapper).setValue(String(KOTAK.id));
      await toSelect(wrapper).setValue(String(KARTON.id));
      await multiplierInput(wrapper).setValue('12');

      expect(wrapper.text()).toContain('Arah tampak terbalik');
    });
  });

  // =========================================================================
  // VALIDATION & SUBMIT
  // =========================================================================
  describe('Validation & Submit', () => {
    it('disabled saat satuan asal dan tujuan sama', async () => {
      const wrapper = createWrapper();

      await fromSelect(wrapper).setValue(String(KARTON.id));
      await toSelect(wrapper).setValue(String(KARTON.id));
      await multiplierInput(wrapper).setValue('12');

      expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('disabled saat pengali 0', async () => {
      const wrapper = createWrapper();

      await fromSelect(wrapper).setValue(String(KARTON.id));
      await toSelect(wrapper).setValue(String(KOTAK.id));
      await multiplierInput(wrapper).setValue('0');

      expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('disabled saat pengali lebih dari 4 desimal', async () => {
      const wrapper = createWrapper();

      await fromSelect(wrapper).setValue(String(KARTON.id));
      await toSelect(wrapper).setValue(String(KOTAK.id));
      await multiplierInput(wrapper).setValue('1.23456');

      expect(wrapper.text()).toContain('maksimal 4 angka desimal');
      expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('emit payload global dengan ingredient_id null', async () => {
      const wrapper = createWrapper();

      await fillValid(wrapper);
      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')![0]![0]).toEqual({
        ingredient_id: null,
        from_unit_id: KARTON.id,
        to_unit_id: KOTAK.id,
        multiplier: 12,
        is_active: true,
      });
    });

    it('emit payload bahan dengan ingredient_id terpilih', async () => {
      const wrapper = createWrapper({
        scope: 'ingredient',
        ingredient: { id: 7, name: 'Gula Aren' },
      });

      await fillValid(wrapper);
      await submitButton(wrapper).trigger('click');

      expect((wrapper.emitted('submit')![0]![0] as { ingredient_id: number }).ingredient_id).toBe(7);
    });

    it('menampilkan error validasi dari server', () => {
      const wrapper = createWrapper({
        errors: { multiplier: ['The multiplier must be greater than zero.'] },
      });

      expect(wrapper.text()).toContain('The multiplier must be greater than zero.');
    });
  });

  // =========================================================================
  // EDIT MODE
  // =========================================================================
  describe('Edit mode', () => {
    it('mengisi form dari konversi yang diedit', () => {
      const wrapper = createWrapper({ conversionToEdit: existing });

      expect(wrapper.find('h3').text()).toBe('Edit Konversi');
      expect((fromSelect(wrapper).element as HTMLSelectElement).value).toBe(String(KARTON.id));
      expect((toSelect(wrapper).element as HTMLSelectElement).value).toBe(String(KOTAK.id));
      expect((multiplierInput(wrapper).element as HTMLInputElement).value).toBe('12');
    });
  });
});
