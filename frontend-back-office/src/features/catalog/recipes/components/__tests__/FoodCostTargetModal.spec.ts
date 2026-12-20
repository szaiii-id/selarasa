import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import FoodCostTargetModal from '../FoodCostTargetModal.vue';
import type { CatalogSetting } from '../../types/recipe';

const setting: CatalogSetting = {
  outlet_id: 1,
  target_food_cost_percent: '35.00',
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(FoodCostTargetModal, {
    props: {
      isOpen: true,
      isLoading: false,
      isSaving: false,
      setting,
      canEdit: true,
      errors: {},
      generalError: null,
      ...props,
    },
    global: {
      stubs: { Teleport: true, Transition: false },
    },
  });

describe('FoodCostTargetModal.vue', () => {
  it('seeds the input with the stored target in id-ID format', () => {
    const wrapper = mountModal();
    const input = wrapper.find<HTMLInputElement>('#food-cost-target');

    expect(input.element.value).toBe('35');
    expect(wrapper.text()).toContain('Terakhir diubah');
    expect(wrapper.text()).toContain('Admin Sela');
  });

  it('renders a comma decimal for a fractional target', () => {
    const wrapper = mountModal({
      setting: { ...setting, target_food_cost_percent: '32.50' },
    });

    expect(wrapper.find<HTMLInputElement>('#food-cost-target').element.value).toBe('32,5');
  });

  it('accepts a comma decimal and submits the dot-decimal payload', async () => {
    const wrapper = mountModal();

    await wrapper.find('#food-cost-target').setValue('20,5');
    await wrapper.findAll('button').at(-1)!.trigger('click');

    expect(wrapper.emitted('submit')).toEqual([
      [{ target_food_cost_percent: '20.50' }],
    ]);
  });

  it('blocks values outside 0.01-100 with an explanatory message', async () => {
    const wrapper = mountModal();
    const input = wrapper.find('#food-cost-target');

    await input.setValue('0');
    expect(wrapper.text()).toContain('Masukkan angka antara 0,01 dan 100');

    await input.setValue('100,01');
    expect(wrapper.text()).toContain('Masukkan angka antara 0,01 dan 100');

    await input.setValue('35.5');
    await wrapper.findAll('button').at(-1)!.trigger('click');
    expect(wrapper.emitted('submit')).toEqual([[{ target_food_cost_percent: '35.50' }]]);
  });

  it('shows the server validation error', () => {
    const wrapper = mountModal({
      errors: { target_food_cost_percent: ['Nilai harus antara 0,01 dan 100.'] },
    });

    expect(wrapper.text()).toContain('Nilai harus antara 0,01 dan 100.');
  });

  it('is read-only for a manager', () => {
    const wrapper = mountModal({ canEdit: false });

    expect(wrapper.find<HTMLInputElement>('#food-cost-target').element.disabled).toBe(true);
    expect(wrapper.text()).toContain('Hanya admin yang dapat mengubah target food cost.');
    expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Simpan target');
  });

  it('shows the current policy while it is being refreshed', () => {
    const wrapper = mountModal({ isLoading: true });

    expect(wrapper.text()).not.toContain('Memuat target food cost…');
  });

  it('shows a loading line when there is nothing to display yet', () => {
    const wrapper = mountModal({ isLoading: true, setting: null });

    expect(wrapper.text()).toContain('Memuat target food cost…');
  });

  it('surfaces a general error inside the dialog', () => {
    const wrapper = mountModal({ generalError: 'Gagal memuat target food cost.' });

    expect(wrapper.find('[role="alert"]').text()).toContain('Gagal memuat target food cost.');
  });
});
