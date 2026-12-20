import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useCatalogSettingStore } from '../catalogSettingStore';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getOverview: vi.fn(),
    getCatalogSetting: vi.fn(),
    updateCatalogSetting: vi.fn(),
  },
}));

const setting = {
  outlet_id: 1,
  target_food_cost_percent: '35.00',
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

describe('useCatalogSettingStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('fetchSetting() stores the outlet policy', async () => {
    const store = useCatalogSettingStore();
    vi.mocked(recipeApi.getCatalogSetting).mockResolvedValueOnce({
      data: { data: setting },
    } as never);

    await store.fetchSetting();

    expect(store.setting).toEqual(setting);
    expect(store.isLoading).toBe(false);
    expect(store.errorMessage).toBeNull();
  });

  it('fetchSetting() surfaces a forbidden response', async () => {
    const store = useCatalogSettingStore();
    vi.mocked(recipeApi.getCatalogSetting).mockRejectedValueOnce({
      response: { status: 403, data: { message: 'This action is unauthorized.' } },
    });

    await store.fetchSetting();

    expect(store.setting).toBeNull();
    expect(store.errorStatus).toBe(403);
    expect(store.errorMessage).toBe('This action is unauthorized.');
  });

  it('saveSetting() updates the stored value on success', async () => {
    const store = useCatalogSettingStore();
    vi.mocked(recipeApi.updateCatalogSetting).mockResolvedValueOnce({
      data: { data: { ...setting, target_food_cost_percent: '20.00' } },
    } as never);

    const ok = await store.saveSetting({ target_food_cost_percent: '20.00' });

    expect(ok).toBe(true);
    expect(recipeApi.updateCatalogSetting).toHaveBeenCalledWith({
      target_food_cost_percent: '20.00',
    });
    expect(store.setting?.target_food_cost_percent).toBe('20.00');
    expect(store.isSaving).toBe(false);
  });

  it('saveSetting() routes 422 errors to the field errors', async () => {
    const store = useCatalogSettingStore();
    vi.mocked(recipeApi.updateCatalogSetting).mockRejectedValueOnce({
      response: {
        status: 422,
        data: { errors: { target_food_cost_percent: ['The value must be between 0.01 and 100.'] } },
      },
    });

    const ok = await store.saveSetting({ target_food_cost_percent: '101.00' });

    expect(ok).toBe(false);
    expect(store.validationErrors.target_food_cost_percent).toEqual([
      'The value must be between 0.01 and 100.',
    ]);
    expect(store.errorMessage).toBeNull();
    expect(store.isSaving).toBe(false);
  });

  it('saveSetting() keeps a general error for non-validation failures', async () => {
    const store = useCatalogSettingStore();
    vi.mocked(recipeApi.updateCatalogSetting).mockRejectedValueOnce({
      response: { status: 403, data: { message: 'This action is unauthorized.' } },
    });

    const ok = await store.saveSetting({ target_food_cost_percent: '20.00' });

    expect(ok).toBe(false);
    expect(store.errorStatus).toBe(403);
    expect(store.errorMessage).toBe('This action is unauthorized.');
  });
});
