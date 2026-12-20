import { describe, it, expect, vi, beforeEach } from 'vitest';
import { recipeApi } from '../recipeApi';
import api from '@/shared/api/axios';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}));

describe('recipeApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(api.get).mockResolvedValue({} as never);
    vi.mocked(api.post).mockResolvedValue({} as never);
    vi.mocked(api.put).mockResolvedValue({} as never);
    vi.mocked(api.delete).mockResolvedValue({} as never);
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

  // ==========================================
  // VARIANT RECIPE BUILDER
  // ==========================================
  it('reads one variant recipe', () => {
    recipeApi.getVariantRecipe(10);

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/variants/10/recipe');
  });

  it('previews a draft', () => {
    const items = [
      { raw_material_id: 1, unit_id: 2, net_qty: '1.5', sort_order: 0 },
    ];

    recipeApi.previewVariantRecipe(10, { items });

    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/catalog/variants/10/recipe/preview',
      { items },
    );
  });

  it('saves the recipe with the expected version and reason', () => {
    const items = [
      { raw_material_id: 1, unit_id: 2, net_qty: '1.5', sort_order: 0 },
    ];

    recipeApi.saveVariantRecipe(10, { items, expected_version: 3, reason: 'Koreksi porsi' });

    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/variants/10/recipe', {
      items,
      expected_version: 3,
      reason: 'Koreksi porsi',
    });
  });

  it('clears the recipe with a DELETE body', () => {
    recipeApi.clearVariantRecipe(10, { expected_version: 3, reason: 'Tidak dipakai' });

    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/variants/10/recipe', {
      data: { expected_version: 3, reason: 'Tidak dipakai' },
    });
  });

  it('copies from another variant', () => {
    recipeApi.copyVariantRecipe(10, {
      source_variant_id: 11,
      expected_version: 3,
      reason: null,
    });

    expect(api.post).toHaveBeenCalledWith('/backoffice/catalog/variants/10/recipe/copy', {
      source_variant_id: 11,
      expected_version: 3,
      reason: null,
    });
  });

  // ==========================================
  // REVISION HISTORY
  // ==========================================
  it('lists the revisions of a variant with pagination params', () => {
    recipeApi.getVariantRevisions(10, { page: 2, per_page: 15 });

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/variants/10/recipe/revisions', {
      params: { page: 2, per_page: 15 },
    });
  });

  it('lists the revisions without params by default', () => {
    recipeApi.getVariantRevisions(10);

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/variants/10/recipe/revisions', {
      params: {},
    });
  });

  it('reads one revision by id', () => {
    recipeApi.getVariantRevision(10, 42);

    expect(api.get).toHaveBeenCalledWith(
      '/backoffice/catalog/variants/10/recipe/revisions/42',
    );
  });
});
