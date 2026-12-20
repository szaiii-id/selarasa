import { describe, it, expect, beforeEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import { reactive } from 'vue';
import RecipeIndex from '../RecipeIndex.vue';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';

// ============================================================
// SHARED MOCK STATE
// ============================================================
const mockRole = { value: 'admin' as string };
const mockFilters = reactive({
  search: '',
  category_id: '',
  stock_mode: '',
  is_active: '',
  has_recipe: '',
  cost_status: '',
  margin_status: '',
  page: 1,
});
const mockApplyFilters = vi.fn();
const mockChangePage = vi.fn();

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getOverview: vi.fn(),
    getCatalogSetting: vi.fn(),
    updateCatalogSetting: vi.fn(),
  },
}));

vi.mock('@/features/catalog/categories/api/catalogCategoryApi', () => ({
  catalogCategoryApi: {
    getCategories: vi.fn(),
    getCategoryById: vi.fn(),
    createCategory: vi.fn(),
    updateCategory: vi.fn(),
    deleteCategory: vi.fn(),
  },
}));

vi.mock('@/shared/composables/useTableFilters', () => ({
  useTableFilters: () => ({
    filters: mockFilters,
    applyFilters: mockApplyFilters,
    changePage: mockChangePage,
  }),
}));

vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: () => ({ user: { role: mockRole.value } }),
}));

// ============================================================
// FIXTURES
// ============================================================
const row = {
  product_id: 1,
  product_name: 'Nasi Goreng',
  product_sku: 'NASI-01',
  category_id: 2,
  category_name: 'Makanan',
  variant_id: 10,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  is_active: true,
  stock_mode: 'recipe' as const,
  recipe_version: 1,
  has_recipe: true,
  items: [],
  summary: {
    cost_status: 'complete' as const,
    margin_status: 'healthy' as const,
    target_food_cost_percent: '35.00',
    total_hpp: '6000.00',
    known_hpp_subtotal: '6000.00',
    uncosted_materials: [],
    outlet_price: '32000.00',
    gross_margin: '26000.00',
    food_cost_percent: '18.75',
  },
};

const setting = {
  outlet_id: 1,
  target_food_cost_percent: '35.00',
  updated_by: 'Admin Sela',
  updated_at: '2026-12-20T10:00:00+00:00',
};

const FoodCostTargetModalStub = {
  name: 'FoodCostTargetModal',
  props: ['isOpen', 'canEdit', 'setting'],
  emits: ['close', 'submit'],
  template: '<div data-test="target-modal" />',
};

const mountPage = () =>
  mount(RecipeIndex, {
    global: {
      stubs: {
        RecipeFilterBar: true,
        RecipeTable: true,
        FoodCostTargetModal: FoodCostTargetModalStub,
        SuccessModal: true,
        Teleport: true,
      },
    },
  });

describe('RecipeIndex.vue', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
    mockRole.value = 'admin';
    Object.assign(mockFilters, {
      search: '',
      category_id: '',
      stock_mode: '',
      is_active: '',
      has_recipe: '',
      cost_status: '',
      margin_status: '',
      page: 1,
    });

    vi.mocked(recipeApi.getOverview).mockImplementation((async (params = {}) => {
      // The four summary counters ask for a single row.
      if (params.per_page === 1) {
        return { data: { data: [], meta: { total: 2 } } };
      }
      return {
        data: {
          data: [row],
          meta: { current_page: 1, last_page: 2, per_page: 15, total: 16 },
        },
      };
    }) as never);

    vi.mocked(recipeApi.getCatalogSetting).mockResolvedValue({
      data: { data: setting },
    } as never);

    vi.mocked(recipeApi.updateCatalogSetting).mockResolvedValue({
      data: { data: { ...setting, target_food_cost_percent: '20.00' } },
    } as never);

    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValue({
      data: { data: [] },
    } as never);
  });

  // =========================================================================
  // LIFECYCLE
  // =========================================================================
  it('loads the overview, the categories, the setting and the summary on mount', async () => {
    mountPage();
    await flushPromises();

    expect(recipeApi.getOverview).toHaveBeenCalledWith(
      expect.objectContaining({ page: 1, per_page: 15 }),
    );
    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith(
      expect.objectContaining({ all: 'true' }),
    );
    expect(recipeApi.getCatalogSetting).toHaveBeenCalledTimes(1);

    const summaryCalls = vi
      .mocked(recipeApi.getOverview)
      .mock.calls.filter(([params]) => params?.per_page === 1);
    expect(summaryCalls).toHaveLength(4);
  });

  it('never sends financial filters nor reads the setting for inventory', async () => {
    mockRole.value = 'inventory';

    const wrapper = mountPage();
    await flushPromises();

    expect(recipeApi.getCatalogSetting).not.toHaveBeenCalled();

    const calls = vi.mocked(recipeApi.getOverview).mock.calls;
    expect(calls).toHaveLength(1);
    expect(calls[0]![0]!.cost_status).toBeUndefined();
    expect(calls[0]![0]!.margin_status).toBeUndefined();

    expect(wrapper.text()).toContain('Akses inventory bersifat baca saja.');
    expect(wrapper.text()).not.toContain('Belum punya resep');
  });

  it('does not offer the target setting to inventory', async () => {
    mockRole.value = 'inventory';

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.find('button[aria-haspopup="dialog"]').exists()).toBe(false);
  });

  // =========================================================================
  // SUMMARY CARDS AS FILTERS
  // =========================================================================
  it('toggles a summary filter when its card is clicked', async () => {
    const wrapper = mountPage();
    await flushPromises();

    const firstCard = wrapper.find(
      'section[aria-labelledby="recipe-summary-heading"] button',
    );

    await firstCard.trigger('click');
    expect(mockFilters.has_recipe).toBe('false');
    expect(mockApplyFilters).toHaveBeenCalled();
    expect(mockFilters.page).toBe(1);

    await firstCard.trigger('click');
    expect(mockFilters.has_recipe).toBe('');
  });

  // =========================================================================
  // PAGINATION
  // =========================================================================
  it('moves to the next page through the pagination controls', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper
      .find('nav[aria-label="Navigasi halaman resep"] button:last-child')
      .trigger('click');

    expect(mockChangePage).toHaveBeenCalledWith(2);
  });

  // =========================================================================
  // FOOD COST TARGET
  // =========================================================================
  it('opens the target dialog and saves a new value', async () => {
    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find('button[aria-haspopup="dialog"]').trigger('click');
    await flushPromises();

    // Re-read while the dialog is open, keeping the last known value.
    expect(recipeApi.getCatalogSetting).toHaveBeenCalledTimes(2);

    wrapper
      .findComponent({ name: 'FoodCostTargetModal' })
      .vm.$emit('submit', { target_food_cost_percent: '20.00' });
    await flushPromises();

    expect(recipeApi.updateCatalogSetting).toHaveBeenCalledWith({
      target_food_cost_percent: '20.00',
    });
    // The overview and the summary are recomputed with the new target.
    expect(recipeApi.getOverview).toHaveBeenCalledTimes(1 + 4 + 1 + 4);
  });
});
