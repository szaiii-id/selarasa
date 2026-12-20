import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useRecipeBuilderStore } from '../recipeBuilderStore';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import { unitApi } from '@/features/inventory/units/api/unitApi';
import type { MaterialUnitOption } from '@/features/inventory/units/types/unit';
import type { RecipeDetail, RecipeDetailItem, RecipeDetailSummary } from '../../types/recipe';

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getVariantRecipe: vi.fn(),
    previewVariantRecipe: vi.fn(),
    saveVariantRecipe: vi.fn(),
    clearVariantRecipe: vi.fn(),
    copyVariantRecipe: vi.fn(),
  },
}));

vi.mock('@/features/inventory/units/api/unitApi', () => ({
  unitApi: { getMaterialUnits: vi.fn() },
}));

// ============================================================
// FIXTURES
// ============================================================
const makeSummary = (overrides: Partial<RecipeDetailSummary> = {}): RecipeDetailSummary => ({
  cost_status: 'complete',
  margin_status: 'healthy',
  target_food_cost_percent: '35.00',
  total_hpp: '18000.00',
  known_hpp_subtotal: '18000.00',
  uncosted_materials: [],
  outlet_price: '32000.00',
  gross_margin: '14000.00',
  food_cost_percent: '56.25',
  ...overrides,
});

const makeItem = (overrides: Partial<RecipeDetailItem> = {}): RecipeDetailItem => ({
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
  ...overrides,
});

const makeDetail = (overrides: Partial<RecipeDetail> = {}): RecipeDetail => ({
  product_id: 1,
  product_name: 'Nasi Goreng',
  variant_id: 10,
  variant_sku: 'NASI-01-REG',
  variant_name: 'Regular',
  stock_mode: 'recipe',
  recipe_version: 3,
  outlet_code: 'OUT-01',
  items: [makeItem()],
  summary: makeSummary(),
  ...overrides,
});

const makeUnit = (overrides: Partial<MaterialUnitOption> = {}): MaterialUnitOption => ({
  id: 5,
  code: 'KG',
  name: 'Kilogram',
  dimension: 'mass',
  is_active: true,
  is_base_unit: false,
  is_default_purchase_unit: false,
  is_default_recipe_unit: false,
  factor_to_base: '1000.0000',
  ...overrides,
});

describe('useRecipeBuilderStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
    vi.mocked(unitApi.getMaterialUnits).mockResolvedValue({
      data: {
        data: [
          makeUnit({ id: 5, code: 'KG', is_default_recipe_unit: true }),
          makeUnit({ id: 6, code: 'G', is_base_unit: true, factor_to_base: '1.0000' }),
        ],
      },
    } as never);
  });

  // =========================================================================
  // LOAD
  // =========================================================================
  it('loadRecipe() fills the detail, formats the lines and starts previewed', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);

    await store.loadRecipe(10);

    expect(recipeApi.getVariantRecipe).toHaveBeenCalledWith(10);
    expect(store.detail?.variant_id).toBe(10);
    expect(store.recipeVersion).toBe(3);
    expect(store.lines).toHaveLength(1);
    expect(store.lines[0]!.net_qty).toBe('1,5');
    expect(store.previewStatus).toBe('ready');
    expect(store.canSave).toBe(false);
    expect(store.isDirty).toBe(false);
  });

  it('loadRecipe() surfaces the API error', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockRejectedValueOnce({
      response: { status: 404, data: { message: 'Variant not found.' } },
    });

    await store.loadRecipe(99);

    expect(store.loadError).toBe('Variant not found.');
    expect(store.loadErrorStatus).toBe(404);
    expect(store.isLoading).toBe(false);
  });

  // =========================================================================
  // DRAFT LINES
  // =========================================================================
  it('adds, moves and removes lines', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.addLine();
    expect(store.lines).toHaveLength(2);
    expect(store.previewStatus).toBe('pending');

    const firstKey = store.lines[0]!.key;
    store.moveLine(0, 1);
    expect(store.lines[1]!.key).toBe(firstKey);

    store.removeLine(1);
    expect(store.lines).toHaveLength(1);
  });

  it('caps the lines by stock mode (direct = one line)', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({
      data: { data: makeDetail({ stock_mode: 'direct' }) },
    } as never);
    await store.loadRecipe(10);

    expect(store.maxLines).toBe(1);
    expect(store.canAddLine).toBe(false);
    expect(store.lineCountError).toBeNull();
  });

  it('normalises the typed quantity into the payload', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.setLineQty(0, '2,25');

    expect(store.payloadItems?.[0]).toEqual({
      raw_material_id: 1,
      unit_id: 5,
      net_qty: '2.25',
      sort_order: 0,
    });
    expect(store.previewStatus).toBe('pending');
  });

  it('loads the units of a material once and preselects the default recipe unit', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.addLine();
    await store.setLineMaterial(1, 2);
    await store.setLineMaterial(1, 2);

    expect(unitApi.getMaterialUnits).toHaveBeenCalledTimes(1);
    expect(unitApi.getMaterialUnits).toHaveBeenCalledWith(2);
    expect(store.lines[1]!.unit_id).toBe(5);

    // A second line with the same material reuses the cache.
    store.addLine();
    await store.setLineMaterial(2, 2);
    expect(unitApi.getMaterialUnits).toHaveBeenCalledTimes(1);
  });

  // =========================================================================
  // PREVIEW
  // =========================================================================
  it('previewRecipe() stores the draft summary and unblocks save', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.setLineQty(0, '2');
    vi.mocked(recipeApi.previewVariantRecipe).mockResolvedValueOnce({
      data: { data: makeDetail({ summary: makeSummary({ total_hpp: '24000.00' }) }) },
    } as never);

    const ok = await store.previewRecipe(10);

    expect(ok).toBe(true);
    expect(recipeApi.previewVariantRecipe).toHaveBeenCalledWith(10, {
      items: [{ raw_material_id: 1, unit_id: 5, net_qty: '2', sort_order: 0 }],
    });
    expect(store.previewStatus).toBe('ready');
    expect(store.summary?.total_hpp).toBe('24000.00');
    expect(store.canSave).toBe(true);
  });

  it('does not call the API while a line is incomplete', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.addLine();
    const ok = await store.previewRecipe(10);

    expect(ok).toBe(false);
    expect(recipeApi.previewVariantRecipe).not.toHaveBeenCalled();
    expect(store.previewStatus).toBe('pending');
    expect(store.canSave).toBe(false);
  });

  it('keeps save blocked after a failed preview', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.setLineQty(0, '2');
    vi.mocked(recipeApi.previewVariantRecipe).mockRejectedValueOnce({
      response: {
        status: 422,
        data: {
          message: 'The given data was invalid.',
          errors: { 'items.0.net_qty': ['The net quantity must be greater than zero.'] },
        },
      },
    });

    await store.previewRecipe(10);

    expect(store.previewStatus).toBe('error');
    expect(store.previewError).toBe('The given data was invalid.');
    expect(store.previewErrors['items.0.net_qty']).toEqual([
      'The net quantity must be greater than zero.',
    ]);
    expect(store.canSave).toBe(false);
  });

  it('ignores a stale preview response', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);
    store.setLineQty(0, '2');

    let resolveFirst!: (value: unknown) => void;
    vi.mocked(recipeApi.previewVariantRecipe)
      .mockImplementationOnce(
        () => new Promise((resolve) => {
          resolveFirst = resolve;
        }) as never,
      )
      .mockResolvedValueOnce({
        data: { data: makeDetail({ summary: makeSummary({ total_hpp: '22222.00' }) }) },
      } as never);

    const first = store.previewRecipe(10);
    const second = store.previewRecipe(10);
    await second;

    resolveFirst({
      data: { data: makeDetail({ summary: makeSummary({ total_hpp: '11111.00' }) }) },
    });
    await first;

    expect(store.summary?.total_hpp).toBe('22222.00');
  });

  it('drops an in-flight preview when the draft changes', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    let resolvePreview!: (value: unknown) => void;
    vi.mocked(recipeApi.previewVariantRecipe).mockImplementationOnce(
      () => new Promise((resolve) => {
        resolvePreview = resolve;
      }) as never,
    );

    store.setLineQty(0, '2');
    const pending = store.previewRecipe(10);

    // Editing while the request runs makes its answer obsolete.
    store.setLineQty(0, '3');
    resolvePreview({
      data: { data: makeDetail({ summary: makeSummary({ total_hpp: '99999.00' }) }) },
    });
    await pending;

    expect(store.summary?.total_hpp).toBe('18000.00');
    expect(store.previewStatus).toBe('pending');
  });

  // =========================================================================
  // SAVE / CLEAR / COPY
  // =========================================================================
  const previewDirtyDraft = async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    store.setLineQty(0, '2');
    vi.mocked(recipeApi.previewVariantRecipe).mockResolvedValueOnce({
      data: { data: makeDetail() },
    } as never);
    await store.previewRecipe(10);

    return store;
  };

  it('saveRecipe() sends the expected version and applies the new detail', async () => {
    const store = await previewDirtyDraft();
    store.reason = 'Koreksi porsi';
    vi.mocked(recipeApi.saveVariantRecipe).mockResolvedValueOnce({
      data: { changed: true, data: makeDetail({ recipe_version: 4 }) },
    } as never);

    const saved = await store.saveRecipe(10);

    expect(saved).toBe(true);
    expect(recipeApi.saveVariantRecipe).toHaveBeenCalledWith(10, {
      items: [{ raw_material_id: 1, unit_id: 5, net_qty: '2', sort_order: 0 }],
      expected_version: 3,
      reason: 'Koreksi porsi',
    });
    expect(store.recipeVersion).toBe(4);
    expect(store.reason).toBe('');
    expect(store.successMessage).toContain('versi 4');
  });

  it('saveRecipe() turns a 409 into a conflict and keeps the draft', async () => {
    const store = await previewDirtyDraft();
    vi.mocked(recipeApi.saveVariantRecipe).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'The recipe was changed by someone else.' } },
    });

    const saved = await store.saveRecipe(10);

    expect(saved).toBe(false);
    expect(store.conflictMessage).toBe('Resep telah diubah oleh pengguna lain.');
    expect(store.saveError).toContain('Muat ulang versi terbaru');
    expect(store.versionConflict).toBe(true);
    expect(store.canSave).toBe(false);
    expect(store.lines[0]!.net_qty).toBe('2');
  });

  it('clearRecipe() sends the current version and the mandatory reason', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    vi.mocked(recipeApi.clearVariantRecipe).mockResolvedValueOnce({
      data: { changed: true, data: makeDetail({ items: [], recipe_version: 4 }) },
    } as never);

    const cleared = await store.clearRecipe(10, '  Tidak dipakai  ');

    expect(cleared).toBe(true);
    expect(recipeApi.clearVariantRecipe).toHaveBeenCalledWith(10, {
      expected_version: 3,
      reason: 'Tidak dipakai',
    });
    expect(store.lines).toHaveLength(0);
    expect(store.recipeVersion).toBe(4);
  });

  it('copyRecipe() sends the source variant and the expected version', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({ data: { data: makeDetail() } } as never);
    await store.loadRecipe(10);

    vi.mocked(recipeApi.copyVariantRecipe).mockResolvedValueOnce({
      data: { changed: true, data: makeDetail({ recipe_version: 4 }) },
    } as never);

    const copied = await store.copyRecipe(10, 11);

    expect(copied).toBe(true);
    expect(recipeApi.copyVariantRecipe).toHaveBeenCalledWith(10, {
      source_variant_id: 11,
      expected_version: 3,
      reason: null,
    });
    expect(store.recipeVersion).toBe(4);
  });

  // =========================================================================
  // DIRTY SEMANTICS
  // =========================================================================
  it('does not treat a reorder as a version-changing edit', async () => {
    const store = useRecipeBuilderStore();
    vi.mocked(recipeApi.getVariantRecipe).mockResolvedValueOnce({
      data: { data: makeDetail({ items: [makeItem(), makeItem({ raw_material_id: 2, input_unit_id: 6 })] }) },
    } as never);
    await store.loadRecipe(10);

    store.moveLine(0, 1);

    expect(store.isDirty).toBe(false);
    expect(store.previewStatus).toBe('pending');
    expect(store.canSave).toBe(false);
  });
});
