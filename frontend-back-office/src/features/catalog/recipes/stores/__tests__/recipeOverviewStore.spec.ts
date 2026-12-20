import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useRecipeOverviewStore } from '../recipeOverviewStore';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import type { RecipeOverviewRow } from '@/features/catalog/recipes/types/recipe';

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getOverview: vi.fn(),
    getCatalogSetting: vi.fn(),
    updateCatalogSetting: vi.fn(),
  },
}));

const makeRow = (overrides: Partial<RecipeOverviewRow> = {}): RecipeOverviewRow => ({
  product_id: 1,
  product_name: 'Nasi Goreng',
  product_sku: 'NASI-01',
  category_id: 2,
  category_name: 'Makanan',
  variant_id: 10,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  is_active: true,
  stock_mode: 'recipe',
  recipe_version: 1,
  has_recipe: true,
  items: [],
  summary: {
    cost_status: 'complete',
    margin_status: 'healthy',
    target_food_cost_percent: '35.00',
    total_hpp: '6000.00',
    known_hpp_subtotal: '6000.00',
    uncosted_materials: [],
    outlet_price: '32000.00',
    gross_margin: '26000.00',
    food_cost_percent: '18.75',
  },
  ...overrides,
});

describe('useRecipeOverviewStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  // =========================================================================
  // LIST & PAGINATION
  // =========================================================================
  it('fetchOverview() fills the rows and pagination from meta', async () => {
    const store = useRecipeOverviewStore();
    const rows = [makeRow(), makeRow({ variant_id: 11 })];

    vi.mocked(recipeApi.getOverview).mockResolvedValueOnce({
      data: {
        data: rows,
        meta: { current_page: 2, last_page: 5, per_page: 15, total: 61 },
      },
    } as never);

    await store.fetchOverview({ page: 2, has_recipe: true });

    expect(recipeApi.getOverview).toHaveBeenCalledWith({ page: 2, has_recipe: true });
    expect(store.rows).toEqual(rows);
    expect(store.pagination).toEqual({
      current_page: 2,
      last_page: 5,
      per_page: 15,
      total: 61,
    });
    expect(store.isLoading).toBe(false);
  });

  it('fetchOverview() surfaces API errors and resets loading', async () => {
    const store = useRecipeOverviewStore();

    vi.mocked(recipeApi.getOverview).mockRejectedValueOnce({
      response: { status: 403, data: { message: 'This action is unauthorized.' } },
    });

    await store.fetchOverview();

    expect(store.errorMessage).toBe('This action is unauthorized.');
    expect(store.errorStatus).toBe(403);
    expect(store.isLoading).toBe(false);
  });

  // =========================================================================
  // SUMMARY COUNTERS
  // =========================================================================
  it('fetchSummary() queries each counter and reads meta.total', async () => {
    const store = useRecipeOverviewStore();

    vi.mocked(recipeApi.getOverview)
      .mockResolvedValueOnce({ data: { data: [], meta: { total: 4 } } } as never)
      .mockResolvedValueOnce({ data: { data: [], meta: { total: 7 } } } as never)
      .mockResolvedValueOnce({ data: { data: [], meta: { total: 3 } } } as never)
      .mockResolvedValueOnce({ data: { data: [], meta: { total: 1 } } } as never);

    await store.fetchSummary();

    expect(vi.mocked(recipeApi.getOverview).mock.calls.map(([params]) => params)).toEqual([
      { has_recipe: false, per_page: 1 },
      { cost_status: 'incomplete', per_page: 1 },
      { margin_status: 'warning', per_page: 1 },
      { margin_status: 'negative', per_page: 1 },
    ]);
    expect(store.summaryCounts).toEqual({
      missing_recipe: 4,
      incomplete_hpp: 7,
      over_target: 3,
      negative_margin: 1,
    });
    expect(store.summaryError).toBeNull();
    expect(store.isSummaryLoading).toBe(false);
  });

  it('fetchSummary() keeps the counts that loaded and flags the failures', async () => {
    const store = useRecipeOverviewStore();

    vi.mocked(recipeApi.getOverview)
      .mockResolvedValueOnce({ data: { data: [], meta: { total: 4 } } } as never)
      .mockRejectedValueOnce(new Error('network'))
      .mockResolvedValueOnce({ data: { data: [], meta: { total: 3 } } } as never)
      .mockRejectedValueOnce(new Error('network'));

    await store.fetchSummary();

    expect(store.summaryCounts).toEqual({
      missing_recipe: 4,
      incomplete_hpp: null,
      over_target: 3,
      negative_margin: null,
    });
    expect(store.summaryError).not.toBeNull();
  });

  it('clearSummary() resets the counters', async () => {
    const store = useRecipeOverviewStore();
    store.summaryCounts.missing_recipe = 9;

    store.clearSummary();

    expect(store.summaryCounts).toEqual({
      missing_recipe: null,
      incomplete_hpp: null,
      over_target: null,
      negative_margin: null,
    });
    expect(store.summaryError).toBeNull();
  });
});
