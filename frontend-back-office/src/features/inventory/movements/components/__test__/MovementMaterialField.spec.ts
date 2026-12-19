// @vitest-environment jsdom
import { describe, it, expect } from 'vitest';
import { mount } from '@vue/test-utils';
import MovementMaterialField from '../MovementMaterialField.vue';
import type { MaterialOption } from '@/features/inventory/materials/composables/useMaterialOptions';

describe('MovementMaterialField.vue', () => {
  const materialOptions: MaterialOption[] = [
    {
      value: 1,
      label: 'Fresh Milk UHT',
      sku: 'RM-001',
      unit: 'L',
      currentStock: 100,
      minimumStock: 20,
      isLowStock: false,
      isActive: true,
    },
    {
      value: 2,
      label: 'Coffee Beans',
      sku: 'RM-002',
      unit: 'kg',
      currentStock: 5,
      minimumStock: 10,
      isLowStock: true,
      isActive: true,
    },
  ];

  const createWrapper = (props: Record<string, unknown> = {}) =>
    mount(MovementMaterialField, {
      props: {
        modelValue: '' as number | '',
        materialOptions,
        selectedMaterial: null,
        errors: {},
        ...props,
      },
    });

  it('renders options and emits numeric modelValue on select', async () => {
    const wrapper = createWrapper();
    const select = wrapper.find('select');

    expect(select.text()).toContain('Fresh Milk UHT — RM-001');
    expect(select.text()).toContain('(Stok Rendah)');

    await select.setValue('2');

    expect(wrapper.emitted('update:modelValue')).toEqual([[2]]);
  });

  it('emits empty string when placeholder is selected', async () => {
    const wrapper = createWrapper({ modelValue: 1 });

    await wrapper.find('select').setValue('');

    expect(wrapper.emitted('update:modelValue')).toEqual([['']]);
  });

  it('shows validation error and current-stock hint', () => {
    const wrapper = createWrapper({
      modelValue: 1,
      selectedMaterial: {
        id: 1,
        name: 'Fresh Milk UHT',
        sku: 'RM-001',
        unit: 'L',
        current_stock: 100,
        minimum_stock: 20,
        is_low_stock: false,
        is_active: true,
        category_id: 0,
        created_at: null,
        updated_at: null,
      },
      errors: { raw_material_id: ['Material is required.'] },
    });

    expect(wrapper.text()).toContain('Material is required.');
    expect(wrapper.text()).toContain('Stok saat ini:');
    expect(wrapper.text()).toContain('100.00 L');
    expect(wrapper.text()).toContain('Minimum:');
    expect(wrapper.text()).toContain('20.00 L');
  });
});
