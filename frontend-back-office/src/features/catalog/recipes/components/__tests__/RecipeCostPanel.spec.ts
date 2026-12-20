import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import RecipeCostPanel from '../RecipeCostPanel.vue';
import type { RecipeDetailSummary } from '../../types/recipe';

const summary = (overrides: Partial<RecipeDetailSummary> = {}): RecipeDetailSummary => ({
  cost_status: 'complete',
  margin_status: 'healthy',
  target_food_cost_percent: '35.00',
  total_hpp: '18000.00',
  known_hpp_subtotal: '18000.00',
  uncosted_materials: [],
  outlet_price: '32000.00',
  gross_margin: '14000.00',
  food_cost_percent: '56.25',
  ...overrides,
});

const mountPanel = (props: Record<string, unknown> = {}) =>
  mount(RecipeCostPanel, {
    props: {
      summary: summary(),
      previewStatus: 'ready',
      previewError: null,
      isPreviewing: false,
      isPreviewWaitingForInput: false,
      canSave: true,
      isSaving: false,
      saveError: null,
      saveErrors: {},
      reason: '',
      canCopy: true,
      canClear: true,
      successMessage: null,
      hasLines: true,
      isDirty: true,
      hasVersionConflict: false,
      ...props,
    },
  });

const buttonByText = (wrapper: ReturnType<typeof mountPanel>, text: string) =>
  wrapper.findAll('button').find((button) => button.text().includes(text));

describe('RecipeCostPanel.vue', () => {
  it('renders the HPP, price, margin and food cost against the target', () => {
    const wrapper = mountPanel();

    expect(wrapper.text()).toContain('18.000');
    expect(wrapper.text()).toContain('32.000');
    expect(wrapper.text()).toContain('14.000');
    expect(wrapper.text()).toContain('56,25%');
    expect(wrapper.text()).toContain('target 35,00%');
    expect(wrapper.text()).toContain('di atas target');
    expect(wrapper.text()).toContain('Sehat');
  });

  it('shows the known subtotal with a partial marker when HPP is incomplete', () => {
    const wrapper = mountPanel({
      summary: summary({
        cost_status: 'incomplete',
        total_hpp: null,
        known_hpp_subtotal: '9000.00',
        uncosted_materials: [4, 7],
      }),
    });

    expect(wrapper.text()).toContain('9.000');
    expect(wrapper.text()).toContain('sebagian');
    expect(wrapper.text()).toContain('HPP Belum Lengkap');
    expect(wrapper.text()).toContain('2 bahan belum punya biaya');
  });

  it('warns when the outlet price is missing or the margin is negative', () => {
    const missing = mountPanel({
      summary: summary({
        margin_status: 'pricing_missing',
        outlet_price: null,
        gross_margin: null,
        food_cost_percent: null,
      }),
    });

    expect(missing.text()).toContain('Harga Outlet Belum Diatur');

    const negative = mountPanel({
      summary: summary({ margin_status: 'negative', gross_margin: '-2000.00' }),
    });

    expect(negative.text()).toContain('Margin Negatif');
    expect(negative.text()).toContain('Margin negatif');
  });

  it('blocks save while the preview is pending or failed', () => {
    const pending = mountPanel({ canSave: false, previewStatus: 'pending' });
    expect(buttonByText(pending, 'Simpan Resep')!.attributes('disabled')).toBeDefined();
    expect(pending.text()).toContain('Simpan aktif setelah pratinjau HPP selesai.');

    const failed = mountPanel({
      canSave: false,
      previewStatus: 'error',
      previewError: 'Gagal menghitung HPP draf.',
    });
    expect(buttonByText(failed, 'Simpan Resep')!.attributes('disabled')).toBeDefined();
    expect(failed.text()).toContain('Gagal menghitung HPP draf.');
    expect(failed.text()).toContain('Perbaiki kesalahan pratinjau sebelum menyimpan.');
  });

  it('emits save, copy, clear and reason updates', async () => {
    const wrapper = mountPanel();

    await buttonByText(wrapper, 'Simpan Resep')!.trigger('click');
    await buttonByText(wrapper, 'Salin dari Varian')!.trigger('click');
    await buttonByText(wrapper, 'Kosongkan Resep')!.trigger('click');
    await wrapper.find('textarea').setValue('Koreksi porsi');

    expect(wrapper.emitted('save')).toHaveLength(1);
    expect(wrapper.emitted('copy')).toHaveLength(1);
    expect(wrapper.emitted('clear')).toHaveLength(1);
    expect(wrapper.emitted('update:reason')?.[0]).toEqual(['Koreksi porsi']);
  });

  it('keeps the save hint honest when the version must be reloaded', () => {
    const wrapper = mountPanel({ canSave: false, hasVersionConflict: true });

    expect(wrapper.text()).toContain(
      'Versi resep sudah berubah. Muat ulang versi terbaru sebelum menyimpan.',
    );
    expect(wrapper.text()).not.toContain('Simpan aktif setelah pratinjau HPP selesai.');
  });

  it('offers a retry after a preview failure', async () => {
    const wrapper = mountPanel({ previewStatus: 'error', previewError: 'Jaringan bermasalah.' });

    await buttonByText(wrapper, 'Coba lagi')!.trigger('click');

    expect(wrapper.emitted('retry-preview')).toHaveLength(1);
  });

  it('renders save errors, reason errors and the success message', () => {
    const wrapper = mountPanel({
      saveError: 'Gagal menyimpan resep.',
      saveErrors: { reason: ['Alasan maksimal 500 karakter.'] },
      successMessage: 'Resep tersimpan sebagai versi 4.',
    });

    expect(wrapper.text()).toContain('Gagal menyimpan resep.');
    expect(wrapper.text()).toContain('Alasan maksimal 500 karakter.');
    expect(wrapper.text()).toContain('Resep tersimpan sebagai versi 4.');
  });
});
