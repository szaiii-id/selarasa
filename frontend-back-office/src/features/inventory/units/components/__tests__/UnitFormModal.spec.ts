import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import UnitFormModal from '../UnitFormModal.vue';
import type { Unit } from '../../types/unit';

describe('UnitFormModal.vue', () => {
  const createUnit = (overrides: Partial<Unit> = {}): Unit => ({
    id: 1,
    code: 'KG',
    name: 'Kilogram',
    dimension: 'mass',
    is_active: true,
    created_at: null,
    updated_at: null,
    ...overrides,
  });

  const createWrapper = (props: Record<string, unknown> = {}) =>
    mount(UnitFormModal, {
      props: {
        isOpen: true,
        isLoading: false,
        unitToEdit: null,
        errors: {},
        ...props,
      },
      global: {
        stubs: { Teleport: true, Transition: false },
      },
    });

  const submitButton = (wrapper: ReturnType<typeof createWrapper>) => {
    const buttons = wrapper.findAll('button');
    return buttons[buttons.length - 1]!;
  };

  // =========================================================================
  // RENDERING
  // =========================================================================
  describe('Rendering', () => {
    it('tidak render saat isOpen=false', () => {
      const wrapper = createWrapper({ isOpen: false });

      expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    });

    it('render dialog saat isOpen=true', () => {
      const wrapper = createWrapper();

      const dialog = wrapper.find('[role="dialog"]');
      expect(dialog.exists()).toBe(true);
      expect(dialog.attributes('aria-modal')).toBe('true');
    });

    it('judul create vs edit', () => {
      expect(createWrapper().find('h3').text()).toBe('Tambah Satuan');
      expect(createWrapper({ unitToEdit: createUnit() }).find('h3').text()).toBe('Edit Satuan');
    });

    it('mengisi form saat edit', () => {
      const wrapper = createWrapper({
        unitToEdit: createUnit({ code: 'KARTON', name: 'Karton', dimension: 'packaging' }),
      });

      const textInputs = wrapper.findAll('input[type="text"]');
      expect((textInputs[0]!.element as HTMLInputElement).value).toBe('KARTON');
      expect((textInputs[1]!.element as HTMLInputElement).value).toBe('Karton');
      expect((wrapper.find('select').element as HTMLSelectElement).value).toBe('packaging');
    });
  });

  // =========================================================================
  // VALIDATION
  // =========================================================================
  describe('Validation', () => {
    it('tombol simpan disabled saat form kosong', () => {
      expect(submitButton(createWrapper()).attributes('disabled')).toBeDefined();
    });

    it('tombol simpan enabled setelah kode, nama, dan dimensi terisi', async () => {
      const wrapper = createWrapper();

      await wrapper.find('input[type="text"]').setValue('DUS');
      await wrapper.findAll('input[type="text"]')[1]!.setValue('Dus');
      await wrapper.find('select').setValue('packaging');

      expect(submitButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('menampilkan error validasi dari server', () => {
      const wrapper = createWrapper({
        errors: { code: ['This unit code already exists.'] },
      });

      expect(wrapper.text()).toContain('This unit code already exists.');
      expect(wrapper.find('input[type="text"]').classes()).toContain('border-error');
    });
  });

  // =========================================================================
  // SUBMIT
  // =========================================================================
  describe('Submit', () => {
    it('emit payload dengan kode uppercase dan trim', async () => {
      const wrapper = createWrapper();

      await wrapper.find('input[type="text"]').setValue('  dus  ');
      await wrapper.findAll('input[type="text"]')[1]!.setValue('  Dus Besar ');
      await wrapper.find('select').setValue('packaging');
      await submitButton(wrapper).trigger('click');

      const emitted = wrapper.emitted('submit');
      expect(emitted).toBeTruthy();
      expect(emitted![0]![0]).toEqual({
        code: 'DUS',
        name: 'Dus Besar',
        dimension: 'packaging',
        is_active: true,
      });
    });

    it('tidak emit saat form invalid', async () => {
      const wrapper = createWrapper();

      await submitButton(wrapper).trigger('click');

      expect(wrapper.emitted('submit')).toBeUndefined();
    });

    it('toggle status aktif ikut terkirim', async () => {
      const wrapper = createWrapper();

      await wrapper.find('input[type="text"]').setValue('DUS');
      await wrapper.findAll('input[type="text"]')[1]!.setValue('Dus');
      await wrapper.find('select').setValue('packaging');

      const toggle = wrapper.find('button[role="switch"]');
      await toggle.trigger('click');
      await submitButton(wrapper).trigger('click');

      expect((wrapper.emitted('submit')![0]![0] as { is_active: boolean }).is_active).toBe(false);
    });
  });

  // =========================================================================
  // CLOSE
  // =========================================================================
  describe('Close', () => {
    it('emit close dari tombol X', async () => {
      const wrapper = createWrapper();

      await wrapper.find('button[aria-label="Tutup dialog"]').trigger('click');

      expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('tidak emit close saat isLoading', async () => {
      const wrapper = createWrapper({ isLoading: true });

      await wrapper.find('button[aria-label="Tutup dialog"]').trigger('click');

      expect(wrapper.emitted('close')).toBeUndefined();
    });
  });
});
