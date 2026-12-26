import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { useModifierSimulationStore } from '@/features/catalog/modifiers/stores/modifierSimulationStore';
import ModifierRuleEditor from '../ModifierRuleEditor.vue';
vi.mock('@/features/catalog/modifiers/api/modifierApi', () => ({
  modifierApi: {
    getMaterials: vi.fn(),
    getUnits: vi.fn(),
    getProducts: vi.fn(),
  },
}));
import type {
  ModifierLookupMaterial,
  ModifierLookupUnit,
  ModifierOption,
  ModifierRulesResponse,
} from '@/features/catalog/modifiers/types/modifier';

const option: ModifierOption = {
  id: 5,
  modifier_group_id: 1,
  name: 'Oat Milk',
  default_price_delta: '3000.00',
  sort_order: 0,
  is_active: true,
  version: 2,
  created_at: null,
  updated_at: null,
};

const rulesResponse = (rules: ModifierRulesResponse['rules']): ModifierRulesResponse => ({
  modifier_option_id: 5,
  modifier_group_id: 1,
  name: 'Oat Milk',
  version: 2,
  rules,
});

const materials: ModifierLookupMaterial[] = [
  { id: 10, name: 'Fresh Milk', sku: 'RM-FRESH', base_unit_id: 1, is_active: true },
  { id: 11, name: 'Oat Milk', sku: 'RM-OAT', base_unit_id: 1, is_active: true },
];

const units: ModifierLookupUnit[] = [
  { id: 1, code: 'ML', name: 'Milliliter', dimension: 'volume', is_active: true },
];

const mountEditor = (props: Record<string, unknown> = {}) => {
  const pinia = createPinia();
  setActivePinia(pinia);
  const simulationStore = useModifierSimulationStore();
  simulationStore.materials = [...materials];
  simulationStore.materialSearchResults = [...materials];

  return mount(ModifierRuleEditor, {
    props: {
      isOpen: true,
      isLoading: false,
      option,
      rulesResponse: rulesResponse([]),
      materials,
      units,
      errors: {},
      generalError: null,
      readonly: false,
      ...props,
    },
    global: { plugins: [pinia], stubs: { Teleport: true, Transition: false } },
  });
};

describe('ModifierRuleEditor.vue', () => {
  it('renders the existing rules', () => {
    const wrapper = mountEditor({
      rulesResponse: rulesResponse([
        {
          id: 1,
          action: 'REMOVE',
          target_raw_material_id: 10,
          replacement_raw_material_id: null,
          qty: null,
          unit_id: null,
        },
      ]),
    });

    expect(wrapper.find('fieldset').exists()).toBe(true);
    expect(wrapper.find<HTMLInputElement>('input[aria-label="Target material"]').element.value).toContain('Fresh Milk');
  });

  it('loads saved rules that arrive after the dialog opens', async () => {
    const wrapper = mountEditor({ rulesResponse: null });

    expect(wrapper.find('fieldset').exists()).toBe(false);

    await wrapper.setProps({
      rulesResponse: rulesResponse([
        {
          id: 1,
          action: 'REMOVE',
          target_raw_material_id: 10,
          replacement_raw_material_id: null,
          qty: null,
          unit_id: null,
        },
      ]),
    });

    expect(wrapper.findAll('fieldset')).toHaveLength(1);
    expect(wrapper.find<HTMLSelectElement>('select[aria-label="Rule action"]').element.value).toBe('REMOVE');
    expect(wrapper.find<HTMLInputElement>('input[aria-label="Target material"]').element.value).toContain('Fresh Milk');
  });

  it('re-syncs the rows when the dialog is reopened with a fresh response', async () => {
    const wrapper = mountEditor({ rulesResponse: null });

    await wrapper.setProps({
      rulesResponse: rulesResponse([
        {
          id: 1,
          action: 'REMOVE',
          target_raw_material_id: 10,
          replacement_raw_material_id: null,
          qty: null,
          unit_id: null,
        },
      ]),
    });
    expect(wrapper.findAll('fieldset')).toHaveLength(1);

    // Close (rows are ignored while hidden), then open again before the next
    // response lands: the builder must be empty instead of showing stale rows.
    await wrapper.setProps({ isOpen: false });
    await wrapper.setProps({ isOpen: true, rulesResponse: null });
    expect(wrapper.find('fieldset').exists()).toBe(false);

    await wrapper.setProps({
      rulesResponse: rulesResponse([
        {
          id: 2,
          action: 'REMOVE',
          target_raw_material_id: 11,
          replacement_raw_material_id: null,
          qty: null,
          unit_id: null,
        },
      ]),
    });

    expect(wrapper.find<HTMLInputElement>('input[aria-label="Target material"]').element.value).toContain('Oat Milk');
  });

  it('adds a rule up to the backend shape', async () => {
    const wrapper = mountEditor();

    await wrapper.findAll('button').find((button) => button.text().includes('Add rule'))!.trigger('click');

    expect(wrapper.findAll('fieldset')).toHaveLength(1);

    await wrapper.find('select[aria-label="Rule action"]').setValue('ADD');

    expect(wrapper.find('input[aria-label="Rule quantity"]').exists()).toBe(true);
    expect(wrapper.find('select[aria-label="Rule unit"]').exists()).toBe(true);
  });

  it('show loading state and disables Add rule while lookups are loading', () => {
    const wrapper = mountEditor({ isLoadingLookups: true });

    expect(wrapper.text()).toContain('Loading materials and units...');

    const addRule = wrapper.findAll('button').find((button) => button.text().includes('Add rule'))!;
    expect(addRule.attributes('disabled')).toBeDefined();
  });

  it('shows lookup error, disables Add rule, and emits retry', async () => {
    const wrapper = mountEditor({ lookupError: 'Failed to load recipe rule lookups.' });

    expect(wrapper.text()).toContain('Failed to load recipe rule lookups.');

    const addRule = wrapper.findAll('button').find((button) => button.text().includes('Add rule'))!;
    expect(addRule.attributes('disabled')).toBeDefined();

    const retry = wrapper.findAll('button').find((button) => button.text() === 'Retry')!;
    await retry.trigger('click');

    expect(wrapper.emitted('retry-lookups')).toHaveLength(1);
  });

  it('keeps save disabled while a rule is incomplete', async () => {
    const wrapper = mountEditor({
      rulesResponse: rulesResponse([
        {
          id: 1,
          action: 'ADD',
          target_raw_material_id: 10,
          replacement_raw_material_id: null,
          qty: null,
          unit_id: null,
        },
      ]),
    });

    const save = wrapper.findAll('button').find((button) => button.text() === 'Save rules')!;
    expect(save.attributes('disabled')).toBeDefined();
  });

  it('keeps save disabled when the same target appears twice', () => {
    const wrapper = mountEditor({
      rulesResponse: rulesResponse([
        {
          id: 1,
          action: 'REMOVE',
          target_raw_material_id: 10,
          replacement_raw_material_id: null,
          qty: null,
          unit_id: null,
        },
        {
          id: 2,
          action: 'SCALE',
          target_raw_material_id: 10,
          replacement_raw_material_id: null,
          qty: '0.5000',
          unit_id: null,
        },
      ]),
    });

    const save = wrapper.findAll('button').find((button) => button.text() === 'Save rules')!;
    expect(save.attributes('disabled')).toBeDefined();
    expect(wrapper.text()).toContain('Each material may appear only once per option.');
  });

  it('emits the normalized payload with the current version', async () => {
    const wrapper = mountEditor();

    await wrapper.findAll('button').find((button) => button.text().includes('Add rule'))!.trigger('click');
    await wrapper.find('select[aria-label="Rule action"]').setValue('ADD');
    const targetInput = wrapper.find('input[aria-label="Target material"]');
    await targetInput.trigger('focus');
    await wrapper.find('[role="option"]').trigger('mousedown');
    await wrapper.find('input[aria-label="Rule quantity"]').setValue('10.0000');
    await wrapper.find('select[aria-label="Rule unit"]').setValue('1');

    await wrapper.findAll('button').find((button) => button.text() === 'Save rules')!.trigger('click');

    expect(wrapper.emitted('save')).toEqual([
      [
        {
          expectedVersion: 2,
          rules: [
            {
              action: 'ADD',
              target_raw_material_id: 10,
              replacement_raw_material_id: null,
              qty: '10.0000',
              unit_id: 1,
            },
          ],
        },
      ],
    ]);
  });

  it('hides every write control in read-only mode', () => {
    const wrapper = mountEditor({ readonly: true });

    expect(wrapper.findAll('button').some((button) => button.text().includes('Add rule'))).toBe(false);
    expect(wrapper.findAll('button').some((button) => button.text() === 'Save rules')).toBe(false);
    expect(wrapper.find('select[aria-label="Rule action"]').exists()).toBe(false);
  });
});
