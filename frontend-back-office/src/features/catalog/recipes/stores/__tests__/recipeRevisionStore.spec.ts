import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import { useRecipeRevisionStore } from '../recipeRevisionStore';
import { recipeApi } from '@/features/catalog/recipes/api/recipeApi';
import type {
  RecipeRevisionDetail,
  RecipeRevisionListItem,
} from '@/features/catalog/recipes/types/recipe';

vi.mock('@/features/catalog/recipes/api/recipeApi', () => ({
  recipeApi: {
    getVariantRevisions: vi.fn(),
    getVariantRevision: vi.fn(),
  },
}));

const revision = (overrides: Partial<RecipeRevisionListItem> = {}): RecipeRevisionListItem => ({
  id: 1,
  version: 1,
  change_type: 'create',
  reason: 'Awal',
  changed_by: 9,
  changed_by_name: 'Admin',
  source_version: null,
  created_at: '2026-12-20T10:00:00+00:00',
  ...overrides,
});

const detail = (overrides: Partial<RecipeRevisionDetail> = {}): RecipeRevisionDetail => ({
  ...revision(),
  source_variant_id: null,
  items_snapshot: [
    {
      raw_material_id: 1,
      unit_id: 5,
      net_qty: '1.0000',
      yield_percent: '100',
      net_qty_base: '1000.0000',
      gross_qty_base: '1000.0000',
    },
  ],
  diff: { added: [], removed: [], changed: [] },
  ...overrides,
});

describe('useRecipeRevisionStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('loads a page of revisions and opens the newest one', async () => {
    const store = useRecipeRevisionStore();

    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValueOnce({
      data: {
        data: [revision({ id: 3, version: 3 }), revision({ id: 2, version: 2 })],
        meta: { current_page: 1, last_page: 2, per_page: 15, total: 16 },
      },
    } as never);
    vi.mocked(recipeApi.getVariantRevision).mockResolvedValueOnce({
      data: { data: detail({ id: 3, version: 3 }) },
    } as never);

    await store.loadRevisions(10);

    expect(recipeApi.getVariantRevisions).toHaveBeenCalledWith(10, { page: 1 });
    expect(store.revisions).toHaveLength(2);
    expect(store.pagination).toEqual({
      current_page: 1,
      last_page: 2,
      per_page: 15,
      total: 16,
    });
    expect(store.canGoNext).toBe(true);
    expect(store.canGoPrevious).toBe(false);
    expect(store.selectedRevisionId).toBe(3);
    expect(recipeApi.getVariantRevision).toHaveBeenCalledWith(10, 3);
    expect(store.detail?.version).toBe(3);
  });

  it('requests the given page and keeps a selection still listed there', async () => {
    const store = useRecipeRevisionStore();
    store.selectedRevisionId = 2;

    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValueOnce({
      data: {
        data: [revision({ id: 2, version: 2 })],
        meta: { current_page: 2, last_page: 2, per_page: 15, total: 16 },
      },
    } as never);

    await store.loadRevisions(10, 2);

    expect(recipeApi.getVariantRevisions).toHaveBeenCalledWith(10, { page: 2 });
    expect(store.selectedRevisionId).toBe(2);
    expect(recipeApi.getVariantRevision).not.toHaveBeenCalled();
  });

  it('falls back to default pagination when the response has no meta', async () => {
    const store = useRecipeRevisionStore();

    vi.mocked(recipeApi.getVariantRevisions).mockResolvedValueOnce({
      data: { data: [] },
    } as never);

    await store.loadRevisions(10);

    expect(store.revisions).toEqual([]);
    expect(store.pagination).toMatchObject({ current_page: 1, last_page: 1, total: 0 });
    expect(store.hasRevisions).toBe(false);
  });

  it('surfaces a list error and clears the history', async () => {
    const store = useRecipeRevisionStore();

    vi.mocked(recipeApi.getVariantRevisions).mockRejectedValueOnce({
      response: { status: 500, data: { message: 'Server error.' } },
    });

    await store.loadRevisions(10);

    expect(store.listError).toBe('Server error.');
    expect(store.revisions).toEqual([]);
    expect(store.isLoadingList).toBe(false);
  });

  it('loads one revision and surfaces a detail error', async () => {
    const store = useRecipeRevisionStore();

    vi.mocked(recipeApi.getVariantRevision).mockRejectedValueOnce({
      response: { status: 404, data: { message: 'Revisi tidak ditemukan.' } },
    });

    await store.selectRevision(10, 99);

    expect(store.selectedRevisionId).toBe(99);
    expect(store.detailError).toBe('Revisi tidak ditemukan.');
    expect(store.detail).toBeNull();
    expect(store.isLoadingDetail).toBe(false);
  });

  it('ignores a slow detail response after a newer selection', async () => {
    const store = useRecipeRevisionStore();

    let resolveFirst: (value: unknown) => void = () => {};
    const first = new Promise((resolve) => {
      resolveFirst = resolve;
    });

    vi.mocked(recipeApi.getVariantRevision)
      .mockReturnValueOnce(first as never)
      .mockResolvedValueOnce({ data: { data: detail({ id: 2, version: 2 }) } } as never);

    const firstCall = store.selectRevision(10, 1);
    await store.selectRevision(10, 2);

    resolveFirst({ data: { data: detail({ id: 1, version: 1 }) } });
    await firstCall;

    expect(store.selectedRevisionId).toBe(2);
    expect(store.detail?.version).toBe(2);
  });

  it('reset clears the state', async () => {
    const store = useRecipeRevisionStore();

    store.revisions = [revision()];
    store.selectedRevisionId = 1;
    store.detail = detail();
    store.listError = 'Old error';
    store.detailError = 'Old detail error';

    store.reset();

    expect(store.revisions).toEqual([]);
    expect(store.selectedRevisionId).toBeNull();
    expect(store.detail).toBeNull();
    expect(store.listError).toBeNull();
    expect(store.detailError).toBeNull();
  });
});
