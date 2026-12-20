import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import VariantRecipe from '../VariantRecipe.vue';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { unitApi } from '@/features/inventory/units/api/unitApi';
import type { RecipeDetail } from '@/features/catalog/recipes/types/recipe';

// ============================================================
// SHARED MOCK STATE
// ============================================================
const mockRole = { value: 'admin' as string };

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { variantId: '10' } }),
}));

vi.mock('@/shared/stores/authStore', () => ({
  useAuthStore: () => ({ user: { role: mockRole.value } }),
}));

vi.mock('@/features/inventory/materials/composables/useMaterialOptions', () => ({
  useMaterialOptions: () => ({
    options: {
      value: [
        { value: 1, label: 'Beras', sku: 'BERAS-01', unit: 'KG', currentStock: 0, minimumStock: 0, isLowStock: false, isActive: true },
      ],
    },
    load: vi.fn(),
  }),
}));

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getOverview: vi.fn(),
    getVariantRecipe: vi.fn(),
    previewVariantRecipe: vi.fn(),
    saveVariantRecipe: vi.fn(),
    clearVariantRecipe: vi.fn(),
    copyVariantRecipe: vi.fn(),
    getVariantRevisions: vi.fn(),
    getVariantRevision: vi.fn(),
  },
}));

vi.mock('@/features/inventory/units/api/unitApi', () => ({
  unitApi: { getMaterialUnits: vi.fn(), getUnits: vi.fn() },
}));

// ============================================================
// FIXTURES
// ============================================================
const detail = (overrides: Partial<RecipeDetail> = {}): RecipeDetail => ({
  product_id: 1,
  product_name: 'Nasi Goreng',
  variant_id: 10,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  stock_mode: 'recipe',
  recipe_version: 3,
  outlet_code: 'OUT-01',
  items: [
    {
      raw_material_id: 1,
      raw_material_name: 'Beras',
      raw_material_sku: 'BERAS-01',
      input_unit_id: 5,
      input_unit_code: 'KG',
      net_qty: '1.5000',
      base_unit_code: 'G',
      net_qty_base: '1500.0000',
      yield_percent: '100.00',
      gross_qty_base: '1500.0000',
      conversion_path: '1 KG = 1000 G',
      cost_available: true,
      wac_unit_cost: '12000.0000',
      line_hpp: '18000.00',
    },
  ],
  summary: {
    cost_status: 'complete',
    margin_status: 'healthy',
    target_food_cost_percent: '35.00',
    total_hpp: '18000.00',
    known_hpp_subtotal: '18000.00',
    uncosted_materials: [],
    outlet_price: '32000.00',
    gross_margin: '14000.00',
    food_cost_percent: '56.25',
  },
  ...overrides,
});

const mountPage = () => {
  const pinia = createPinia();
  setActivePinia(pinia);

  return mount(VariantRecipe, {
    global: {
      plugins: [pinia],
      stubs: { RouterLink: RouterLinkStub, Teleport: true },
    },
  });
};

const buttonByText = (wrapper: ReturnType<typeof mountPage>, text: string) =>
  wrapper.findAll('button').find((button) => button.text().includes(text));

describe('VariantRecipe.vue', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockRole.value = 'admin';

    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValue({ data: { data: detail() } } as never);
    vi.mocked(recipeApi.previewVariantRecipe).mockResolvedValue({ data: { data: detail() } } as never);
    vi.mocked(recipeApi.saveVariantRecipe).mockResolvedValue({
      data: { changed: true, data: detail({ recipe_version: 4 }) },
    } as never);
    vi.mocked(unitApi.getUnits).mockResolvedValue({
      data: { data: [{ id: 5, code: 'KG', name: 'Kilogram' }] },
    } as never);
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  // =========================================================================
  // LOAD & ROLES
  // =========================================================================
  it('loads the variant recipe and renders the builder for admin', async () => {
    const wrapper = mountPage();
    await flushPromises();

    expect(recipeApi.getVariantRecipe).toHaveBeenCalledWith(10);
    expect(wrapper.text()).toContain('Nasi Goreng');
    expect(wrapper.text()).toContain('Regular');
    expect(wrapper.text()).toContain('Ringkasan HPP');
    expect(wrapper.text()).toContain('Komposisi Bahan');
    expect(buttonByText(wrapper, 'Simpan Resep')).toBeDefined();
  });

  it('renders the composition read-only for inventory, without cost or write UI', async () => {
    mockRole.value = 'inventory';

    const inventoryDetail = detail({ summary: undefined, outlet_code: undefined });
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValue({ data: { data: inventoryDetail } } as never);

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.text()).toContain('Beras');
    expect(wrapper.text()).toContain('Komposisi Bahan');
    expect(wrapper.text()).not.toContain('Ringkasan HPP');
    expect(buttonByText(wrapper, 'Simpan Resep')).toBeUndefined();
    expect(buttonByText(wrapper, 'Tambah Bahan')).toBeUndefined();
    expect(recipeApi.previewVariantRecipe).not.toHaveBeenCalled();
  });

  it('shows a notice for products that do not track stock', async () => {
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValue({
      data: { data: detail({ stock_mode: 'none', items: [] }) },
    } as never);

    const wrapper = mountPage();
    await flushPromises();

    expect(wrapper.text()).toContain('Produk ini tidak melacak stok.');
    expect(wrapper.text()).not.toContain('Ringkasan HPP');
  });

  // =========================================================================
  // DEBOUNCED PREVIEW
  // =========================================================================
  it('debounces the preview and only then enables save', async () => {
    vi.useFakeTimers();

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find('input[inputmode="decimal"]').setValue('2');

    // Pending: save is blocked until the preview answers.
    expect(buttonByText(wrapper, 'Simpan Resep')!.attributes('disabled')).toBeDefined();
    expect(recipeApi.previewVariantRecipe).not.toHaveBeenCalled();

    vi.advanceTimersByTime(300);
    await flushPromises();

    expect(recipeApi.previewVariantRecipe).toHaveBeenCalledWith(10, {
      items: [{ raw_material_id: 1, unit_id: 5, net_qty: '2', sort_order: 0 }],
    });
    expect(buttonByText(wrapper, 'Simpan Resep')!.attributes('disabled')).toBeUndefined();
  });

  it('does not preview before the draft is complete', async () => {
    vi.useFakeTimers();

    const wrapper = mountPage();
    await flushPromises();

    await buttonByText(wrapper, 'Tambah Bahan')!.trigger('click');
    vi.advanceTimersByTime(300);
    await flushPromises();

    expect(recipeApi.previewVariantRecipe).not.toHaveBeenCalled();
  });

  // =========================================================================
  // REVISION HISTORY
  // =========================================================================
  it('opens the revision history from the builder header', async () => {
    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValue({
      data: {
        data: [
          {
            id: 21,
            version: 3,
            change_type: 'update',
            reason: 'Koreksi porsi',
            changed_by: 2,
            changed_by_name: 'Manajer',
            source_version: null,
            created_at: '2026-12-20T10:00:00+00:00',
          },
        ],
        meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 },
      },
    } as never);
    vi.mocked(recipeApi.getVariantRevision).mockResolvedValue({
      data: {
        data: {
          id: 21,
          version: 3,
          change_type: 'update',
          reason: 'Koreksi porsi',
          changed_by: 2,
          changed_by_name: 'Manajer',
          source_version: null,
          created_at: '2026-12-20T10:00:00+00:00',
          source_variant_id: null,
          items_snapshot: [],
          diff: { added: [], removed: [], changed: [] },
        },
      },
    } as never);

    const wrapper = mountPage();
    await flushPromises();

    await buttonByText(wrapper, 'Riwayat Revisi')!.trigger('click');
    await flushPromises();

    expect(recipeApi.getVariantRevisions).toHaveBeenCalledWith(10, { page: 1 });
    expect(wrapper.text()).toContain('Koreksi porsi');
    expect(wrapper.text()).toContain('Manajer');
  });

  // =========================================================================
  // 409 CONFLICT
  // =========================================================================
  it('shows the conflict alert on a 409 and reloads the latest version', async () => {
    vi.useFakeTimers();

    const wrapper = mountPage();
    await flushPromises();

    await wrapper.find('input[inputmode="decimal"]').setValue('2');
    vi.advanceTimersByTime(300);
    await flushPromises();

    vi.mocked(recipeApi.saveVariantRecipe).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'The recipe was changed by someone else.' } },
    });

    await buttonByText(wrapper, 'Simpan Resep')!.trigger('click');
    await flushPromises();

    expect(wrapper.text()).toContain('Resep telah diubah oleh pengguna lain');

    await buttonByText(wrapper, 'Muat Ulang Versi Terbaru')!.trigger('click');
    await flushPromises();

    expect(recipeApi.getVariantRecipe).toHaveBeenCalledTimes(2);
  });
});
