import { describe, it, expect, beforeEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import ModifierSimulatorPanel from '../ModifierSimulatorPanel.vue';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';

vi.mock('@/features/catalog/modifiers/api/modifierApi', () => ({
  modifierApi: {
    getProducts: vi.fn(),
    getProductAttachments: vi.fn(),
    getGroup: vi.fn(),
    simulate: vi.fn(),
    getMaterials: vi.fn(),
    getUnits: vi.fn(),
  },
}));

const groupDetail = {
  id: 1,
  name: 'Pilihan Susu',
  selection_type: 'multiple' as const,
  min_select: 0,
  max_select: 2,
  sort_order: 0,
  is_active: true,
  version: 0,
  options: [
    {
      id: 10,
      modifier_group_id: 1,
      name: 'Oat Milk',
      default_price_delta: '3000.00',
      sort_order: 0,
      is_active: true,
      version: 0,
      outlet_settings: [
        {
          id: 1,
          outlet_id: 1,
          modifier_option_id: 10,
          price_delta: '3000.00',
          is_available: true,
          unavailable_reason: null,
          created_at: null,
          updated_at: null,
        },
      ],
      created_at: null,
      updated_at: null,
    },
  ],
  created_at: null,
  updated_at: null,
};

const attachment = {
  modifier_group_id: 1,
  name: 'Pilihan Susu',
  selection_type: 'multiple' as const,
  min_select: 0,
  max_select: 2,
  is_active: true,
  min_select_override: null,
  max_select_override: null,
  effective_min_select: 0,
  effective_max_select: 2,
  options_count: 1,
  sort_order: 0,
};

const simulation = {
  product_id: 1,
  product_name: 'Latte',
  variant_id: 2,
  variant_sku: 'LAT-REG',
  variant_name: 'Regular',
  stock_mode: 'recipe',
  recipe_version: 3,
  outlet_code: 'OUTLET-01',
  selected_options: [
    {
      id: 10,
      name: 'Oat Milk',
      modifier_group_id: 1,
      modifier_group_name: 'Pilihan Susu',
      price_delta: '3000.00',
      is_available: true,
      unavailable_reason: null,
    },
  ],
  unavailable_options: [],
  components: [
    {
      raw_material_id: 20,
      raw_material_name: 'Oat Milk',
      raw_material_sku: 'RM-OAT',
      base_unit_id: 1,
      base_unit_code: 'ML',
      net_qty_base: '180.0000',
      yield_percent: '100.0000',
      gross_qty_base: '180.0000',
      cost_available: true,
      wac_unit_cost: '10.00000000',
      line_hpp: '1800.00',
    },
  ],
  summary: {
    cost_status: 'complete',
    margin_status: 'healthy',
    target_food_cost_percent: '35.00',
    total_hpp: '1800.00',
    known_hpp_subtotal: '1800.00',
    uncosted_materials: [],
    base_price: '30000.00',
    price_delta_total: '3000.00',
    outlet_price: '33000.00',
    gross_margin: '31200.00',
    food_cost_percent: '5.45',
  },
};

describe('ModifierSimulatorPanel.vue', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();

    vi.mocked(modifierApi.getProducts).mockResolvedValue({
      data: {
        data: [
          {
            id: 1,
            name: 'Latte',
            variants: [{ id: 2, name: 'Regular', sku: 'LAT-REG' }],
          },
        ],
      },
    } as never);
    vi.mocked(modifierApi.getProductAttachments).mockResolvedValue({
      data: { data: [attachment] },
    } as never);
    vi.mocked(modifierApi.getGroup).mockResolvedValue({ data: { data: groupDetail } } as never);
    vi.mocked(modifierApi.simulate).mockResolvedValue({ data: { data: simulation } } as never);
  });

  it('loads the attached groups and renders the simulation result', async () => {
    const pinia = createPinia();
    setActivePinia(pinia);

    const wrapper = mount(ModifierSimulatorPanel, {
      global: { plugins: [pinia] },
    });

    await flushPromises();
    expect(modifierApi.getProducts).toHaveBeenCalled();

    await wrapper.find('#simulator-variant').setValue('2');
    await flushPromises();

    expect(wrapper.text()).toContain('Pilihan Susu');
    expect(wrapper.text()).toContain('Oat Milk');

    await wrapper.find('input[type="checkbox"]').setValue(true);
    await wrapper.findAll('button').find((button) => button.text() === 'Simulate')!.trigger('click');
    await flushPromises();

    expect(modifierApi.simulate).toHaveBeenCalledWith({
      variant_id: 2,
      selected_option_ids: [10],
    });
    expect(wrapper.text()).toContain('cost: complete');
    expect(wrapper.text()).toContain('margin: healthy');
    expect(wrapper.text()).toContain('Final composition');
  });
});
