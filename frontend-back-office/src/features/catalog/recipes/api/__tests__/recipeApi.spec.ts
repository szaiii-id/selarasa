import { describe, it, expect, vi, beforeEach } from 'vitest';
import { recipeApi } from '../recipeApi';
import api from '@/shared/api/axios';

vi.mock('@/shared/api/axios', () => ({
  default: { get: vi.fn(), put: vi.fn() },
}));

describe('recipeApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(api.get).mockResolvedValue({} as never);
    vi.mocked(api.put).mockResolvedValue({} as never);
  });

  it('passes the overview filters as query params', () => {
    recipeApi.getOverview({
      search: 'nasi',
      category_id: 2,
      stock_mode: 'recipe',
      has_recipe: true,
      cost_status: 'incomplete',
      margin_status: 'negative',
      page: 3,
      per_page: 15,
    });

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/recipes', {
      params: {
        search: 'nasi',
        category_id: 2,
        stock_mode: 'recipe',
        has_recipe: true,
        cost_status: 'incomplete',
        margin_status: 'negative',
        page: 3,
        per_page: 15,
      },
    });
  });

  it('reads and updates the catalog setting', () => {
    recipeApi.getCatalogSetting();
    recipeApi.updateCatalogSetting({ target_food_cost_percent: '35.00' });

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/settings');
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/settings', {
      target_food_cost_percent: '35.00',
    });
  });
});
