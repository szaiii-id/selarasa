import { describe, it, expect, beforeEach, vi } from 'vitest';
import { modifierApi } from '../modifierApi';
import api from '@/shared/api/axios';
import type { ModifierRulePayload } from '@/features/catalog/modifiers/types/modifier';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}));

describe('modifierApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('maps the group endpoints', () => {
    modifierApi.getGroups({ search: 'susu', page: 2 });
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/modifier-groups', {
      params: { search: 'susu', page: 2 },
    });

    modifierApi.getGroup(3);
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/modifier-groups/3');

    modifierApi.deleteGroup(3);
    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/modifier-groups/3');
  });

  it('posts a group and an option under its group', () => {
    modifierApi.createGroup({
      name: 'Pilihan Susu',
      selection_type: 'single',
      min_select: 0,
      max_select: 1,
      sort_order: 0,
      is_active: true,
    });

    expect(api.post).toHaveBeenCalledWith('/backoffice/catalog/modifier-groups', expect.any(Object));

    modifierApi.createOption(4, {
      name: 'Oat Milk',
      default_price_delta: '3000.00',
      sort_order: 0,
      is_active: true,
    });

    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/catalog/modifier-groups/4/options',
      expect.any(Object),
    );
  });

  it('puts the option update with expected_version', () => {
    modifierApi.updateOption(8, {
      name: 'Oat Milk',
      default_price_delta: '3000.00',
      sort_order: 0,
      is_active: true,
      expected_version: 2,
    });

    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/modifier-options/8', {
      name: 'Oat Milk',
      default_price_delta: '3000.00',
      sort_order: 0,
      is_active: true,
      expected_version: 2,
    });
  });

  it('puts the outlet setting', () => {
    modifierApi.updateOutletSetting(8, {
      price_delta: '4000.00',
      is_available: false,
      unavailable_reason: 'Sold out',
    });

    expect(api.put).toHaveBeenCalledWith(
      '/backoffice/catalog/modifier-options/8/outlet-settings',
      expect.objectContaining({ price_delta: '4000.00' }),
    );
  });

  it('gets and replaces rules with expected_version', () => {
    modifierApi.getRules(8);
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/modifier-options/8/rules');

    const rules: ModifierRulePayload[] = [
      {
        action: 'REMOVE',
        target_raw_material_id: 1,
        replacement_raw_material_id: null,
        qty: null,
        unit_id: null,
      },
    ];

    modifierApi.updateRules(8, 3, rules);
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/modifier-options/8/rules', {
      expected_version: 3,
      rules,
    });
  });

  it('maps product attachments and simulation', () => {
    modifierApi.getProductAttachments(2);
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/products/2/modifier-groups');

    modifierApi.updateProductAttachments(2, [
      {
        modifier_group_id: 5,
        min_select_override: 1,
        max_select_override: 2,
        sort_order: 0,
      },
    ]);
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/products/2/modifier-groups', {
      groups: [expect.objectContaining({ modifier_group_id: 5 })],
    });

    modifierApi.simulate({ variant_id: 9, selected_option_ids: [1, 2] });
    expect(api.post).toHaveBeenCalledWith('/backoffice/catalog/modifier-simulations', {
      variant_id: 9,
      selected_option_ids: [1, 2],
    });
  });
});
