import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useModifierStore } from '../modifierStore';
import { modifierApi } from '@/features/catalog/modifiers/api/modifierApi';
import type { ModifierGroup } from '@/features/catalog/modifiers/types/modifier';

vi.mock('@/features/catalog/modifiers/api/modifierApi', () => ({
  modifierApi: {
    getGroups: vi.fn(),
    getGroup: vi.fn(),
    createGroup: vi.fn(),
    updateGroup: vi.fn(),
    deleteGroup: vi.fn(),
    createOption: vi.fn(),
    updateOption: vi.fn(),
    deleteOption: vi.fn(),
    updateOutletSetting: vi.fn(),
    getRules: vi.fn(),
    updateRules: vi.fn(),
    getProductAttachments: vi.fn(),
    updateProductAttachments: vi.fn(),
    simulate: vi.fn(),
    getMaterials: vi.fn(),
    getUnits: vi.fn(),
    getProducts: vi.fn(),
  },
}));

const makeGroup = (overrides: Partial<ModifierGroup> = {}): ModifierGroup => ({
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

describe('useModifierStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('fetchGroups() fills rows and pagination', async () => {
    const store = useModifierStore();
    const rows = [makeGroup(), makeGroup({ id: 2, name: 'Level Gula' })];

    vi.mocked(modifierApi.getGroups).mockResolvedValueOnce({
      data: {
        data: rows,
        meta: { current_page: 1, last_page: 3, per_page: 15, total: 40 },
      },
    } as never);

    await store.fetchGroups({ search: 'susu' });

    expect(modifierApi.getGroups).toHaveBeenCalledWith({ search: 'susu' });
    expect(store.groups).toEqual(rows);
    expect(store.pagination.total).toBe(40);
    expect(store.isLoading).toBe(false);
  });

  it('splits a 422 into field errors and a 409 into the general message', async () => {
    const store = useModifierStore();

    vi.mocked(modifierApi.createGroup).mockRejectedValueOnce({
      response: {
        status: 422,
        data: { message: 'Invalid', errors: { name: ['Name already exists.'] } },
      },
    });

    await store.createGroup({
      name: 'X',
      selection_type: 'single',
      min_select: 0,
      max_select: 1,
      sort_order: 0,
      is_active: true,
    });

    expect(store.validationErrors.name).toEqual(['Name already exists.']);

    vi.mocked(modifierApi.deleteGroup).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'Group is attached.' } },
    });

    await store.deleteGroup(1);

    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe('Group is attached.');
  });

  it('updateGroup() stores the returned group', async () => {
    const store = useModifierStore();
    const updated = makeGroup({ name: 'Susu Dingin', version: 1 });

    vi.mocked(modifierApi.updateGroup).mockResolvedValueOnce({ data: { data: updated } } as never);

    const result = await store.updateGroup(1, {
      name: 'Susu Dingin',
      selection_type: 'single',
      min_select: 0,
      max_select: 1,
      sort_order: 0,
      is_active: true,
      expected_version: 0,
    });

    expect(result).toEqual(updated);
    expect(store.currentGroup).toEqual(updated);
  });

  it('fetchRules() and saveRules() keep the rule set and version', async () => {
    const store = useModifierStore();
    const payload = {
      modifier_option_id: 5,
      modifier_group_id: 1,
      name: 'Oat Milk',
      version: 2,
      rules: [],
    };

    vi.mocked(modifierApi.getRules).mockResolvedValueOnce({ data: { data: payload } } as never);
    await store.fetchRules(5);
    expect(store.rules).toEqual(payload);

    vi.mocked(modifierApi.updateRules).mockResolvedValueOnce({
      data: { data: { ...payload, version: 3 } },
    } as never);

    await store.saveRules(5, 2, []);

    expect(modifierApi.updateRules).toHaveBeenCalledWith(5, 2, []);
    expect(store.rules?.version).toBe(3);
  });

  it('fetchProductAttachments() and saveProductAttachments() update the attachment list', async () => {
    const store = useModifierStore();
    const attachments = [
      {
        modifier_group_id: 1,
        name: 'Pilihan Susu',
        selection_type: 'single' as const,
        min_select: 0,
        max_select: 1,
        is_active: true,
        min_select_override: null,
        max_select_override: null,
        effective_min_select: 0,
        effective_max_select: 1,
        options_count: 2,
        sort_order: 0,
      },
    ];

    vi.mocked(modifierApi.getProductAttachments).mockResolvedValueOnce({
      data: { data: attachments },
    } as never);

    await store.fetchProductAttachments(1);
    expect(store.productAttachments).toEqual(attachments);

    vi.mocked(modifierApi.updateProductAttachments).mockResolvedValueOnce({
      data: { data: [] },
    } as never);

    const success = await store.saveProductAttachments(1, []);

    expect(success).toBe(true);
    expect(store.productAttachments).toEqual([]);
  });
});
