import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import ModifierGroupFormModal from '../ModifierGroupFormModal.vue';
import type { ModifierGroup } from '@/features/catalog/modifiers/types/modifier';

const group = (overrides: Partial<ModifierGroup> = {}): ModifierGroup => ({
  id: 1,
  name: 'Pilihan Susu',
  selection_type: 'single',
  min_select: 0,
  max_select: 1,
  sort_order: 0,
  is_active: true,
  version: 0,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(ModifierGroupFormModal, {
    props: {
      isOpen: true,
      isLoading: false,
      groupToEdit: null,
      errors: {},
      generalError: null,
      ...props,
    },
    global: { stubs: { Teleport: true, Transition: false } },
  });

describe('ModifierGroupFormModal.vue', () => {
  it('prefills the form when editing', () => {
    const wrapper = mountModal({
      groupToEdit: group({ name: 'Level Gula', selection_type: 'multiple', min_select: 1, max_select: 3, version: 2 }),
    });

    expect(wrapper.find<HTMLInputElement>('#modifier-group-name').element.value).toBe('Level Gula');
    expect(wrapper.find<HTMLSelectElement>('#modifier-group-type').element.value).toBe('multiple');
    expect(wrapper.find<HTMLInputElement>('#modifier-group-min').element.value).toBe('1');
    expect(wrapper.find<HTMLInputElement>('#modifier-group-max').element.value).toBe('3');
  });

  it('clamps max to 1 when switching to a single-select group', async () => {
    const wrapper = mountModal({
      groupToEdit: group({ selection_type: 'multiple', max_select: 4 }),
    });

    await wrapper.find('#modifier-group-type').setValue('single');

    expect(wrapper.find<HTMLInputElement>('#modifier-group-max').element.value).toBe('1');
  });

  it('emits a normalized payload', async () => {
    const wrapper = mountModal();

    await wrapper.find('#modifier-group-name').setValue('  Extra Topping  ');
    await wrapper.find('#modifier-group-type').setValue('multiple');
    await wrapper.find('#modifier-group-min').setValue('1');
    await wrapper.find('#modifier-group-max').setValue('2');
    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')).toEqual([
      [
        {
          name: 'Extra Topping',
          selection_type: 'multiple',
          min_select: 1,
          max_select: 2,
          sort_order: 0,
          is_active: true,
        },
      ],
    ]);
  });

  it('blocks submit while the name is empty', async () => {
    const wrapper = mountModal();

    await wrapper.find('form').trigger('submit');

    expect(wrapper.emitted('submit')).toBeUndefined();
  });

  it('renders field errors and a general conflict', () => {
    const wrapper = mountModal({
      errors: { name: ['A modifier group with this name already exists.'] },
      generalError: 'Modifier group is still attached to products.',
    });

    expect(wrapper.text()).toContain('A modifier group with this name already exists.');
    expect(wrapper.find('[role="alert"]').text()).toContain('still attached');
    expect(wrapper.find('#modifier-group-name').attributes('aria-invalid')).toBe('true');
  });
});
