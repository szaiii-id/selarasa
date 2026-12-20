import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import CostApprovalSettingsModal from '../CostApprovalSettingsModal.vue';
import type { InventorySetting } from '../../types/approval';

const setting = (overrides: Partial<InventorySetting> = {}): InventorySetting => ({
  id: 1,
  outlet_id: 1,
  outlet_code: 'OUTLET-01',
  outlet_name: 'SelaRasa Pusat',
  cost_variance_threshold_percent: '30.00',
  created_at: null,
  updated_at: null,
  ...overrides,
});

const createWrapper = (props: Record<string, unknown> = {}) =>
  mount(CostApprovalSettingsModal, {
    props: {
      isOpen: true,
      setting: setting(),
      isLoading: false,
      isSaving: false,
      errors: {},
      serverError: null,
      ...props,
    },
    global: {
      stubs: {
        Teleport: true,
        Transition: false,
      },
    },
  });

const findButton = (wrapper: ReturnType<typeof createWrapper>, label: string) =>
  wrapper.findAll('button').find((button) => button.text().trim() === label);

describe('CostApprovalSettingsModal.vue', () => {
  // =========================================================================
  // RENDER
  // =========================================================================
  describe('Render', () => {
    it('[Happy Path] input terisi ambang saat ini dan outlet tampil', () => {
      const wrapper = createWrapper();

      expect((wrapper.find('input').element as HTMLInputElement).value).toBe('30');
      expect(wrapper.text()).toContain('SelaRasa Pusat');
      expect(wrapper.text()).toContain('30%');
    });

    it('[Happy Path] skeleton saat loading tanpa setting', () => {
      const wrapper = createWrapper({ setting: null, isLoading: true });

      expect(wrapper.find('.animate-pulse').exists()).toBe(true);
      expect(wrapper.find('input').exists()).toBe(false);
    });

    it('[Happy Path] error muat + tombol coba lagi', async () => {
      const wrapper = createWrapper({
        setting: null,
        isLoading: false,
        serverError: 'Gagal memuat pengaturan.',
      });

      expect(wrapper.text()).toContain('Gagal memuat pengaturan.');

      await findButton(wrapper, 'Coba Lagi')!.trigger('click');

      expect(wrapper.emitted('retry')).toHaveLength(1);
    });
  });

  // =========================================================================
  // VALIDATION
  // =========================================================================
  describe('Validation', () => {
    it('[Negative Path] nilai kosong ditolak', async () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      await input.setValue('');
      await input.trigger('blur');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');

      expect(wrapper.emitted('save')).toBeUndefined();
      expect(wrapper.text()).toContain('wajib diisi');
    });

    it('[Negative Path] bukan angka ditolak', async () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      await input.setValue('abc');
      await input.trigger('blur');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');

      expect(wrapper.emitted('save')).toBeUndefined();
      expect(wrapper.text()).toContain('angka yang valid');
    });

    it('[Negative Path] di atas 100 ditolak', async () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      await input.setValue('150');
      await input.trigger('blur');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');

      expect(wrapper.emitted('save')).toBeUndefined();
      expect(wrapper.text()).toContain('0 dan 100 persen');
    });

    it('[Edge Case] koma desimal diterima', async () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      await input.setValue('25,5');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');

      expect(wrapper.emitted('save')).toEqual([[25.5]]);
    });

    it('[Happy Path] nilai valid dikirim sebagai angka', async () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      await input.setValue('12.75');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');

      expect(wrapper.emitted('save')).toEqual([[12.75]]);
    });

    it('[Edge Case] batas 0 dan 100 diterima', async () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      await input.setValue('0');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');
      await input.setValue('100');
      await findButton(wrapper, 'Simpan Ambang')!.trigger('click');

      expect(wrapper.emitted('save')).toEqual([[0], [100]]);
    });

    it('[Edge Case] error validasi server tampil di bawah input', () => {
      const wrapper = createWrapper({
        errors: {
          cost_variance_threshold_percent: ['The value must be at most 100.'],
        },
      });

      expect(wrapper.text()).toContain('The value must be at most 100.');
    });

    it('[Edge Case] tombol simpan nonaktif saat menyimpan', () => {
      const wrapper = createWrapper({ isSaving: true });

      expect(findButton(wrapper, 'Simpan Ambang')!.attributes('disabled')).toBeDefined();
    });
  });

  // =========================================================================
  // A11Y
  // =========================================================================
  describe('Accessibility', () => {
    it('[Happy Path] input punya label eksplisit dan aria-describedby', () => {
      const wrapper = createWrapper();
      const input = wrapper.find('input');

      expect(wrapper.find(`label[for="${input.attributes('id')}"]`).exists()).toBe(true);
      expect(input.attributes('aria-describedby')).toBeTruthy();
    });

    it('[Happy Path] dialog punya role dan label', () => {
      const wrapper = createWrapper();
      const dialog = wrapper.find('[role="dialog"]');

      expect(dialog.attributes('aria-modal')).toBe('true');
      expect(dialog.attributes('aria-labelledby')).toBeTruthy();
    });
  });
});
