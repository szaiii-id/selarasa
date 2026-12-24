import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useProductCategoryStore } from '../productCategoryStore';
import { catalogCategoryApi } from '@/features/catalog/categories/api/catalogCategoryApi';
import type {
  ProductCategory,
  ProductCategoryPayload,
} from '@/features/catalog/categories/types/productCategory';

vi.mock('@/features/catalog/categories/api/catalogCategoryApi', () => ({
  catalogCategoryApi: {
    getCategories: vi.fn(),
    getCategoryById: vi.fn(),
    createCategory: vi.fn(),
    updateCategory: vi.fn(),
    deleteCategory: vi.fn(),
  },
}));

const makeCategory = (overrides: Partial<ProductCategory> = {}): ProductCategory => ({
  id: 1,
  parent_id: null,
  name: 'Food',
  slug: 'food',
  sort_order: 0,
  is_active: true,
  created_at: '2026-12-20T10:00:00+00:00',
  updated_at: '2026-12-20T10:00:00+00:00',
  ...overrides,
});

const payload: ProductCategoryPayload = {
  name: 'Beverage',
  parent_id: null,
  sort_order: 1,
  is_active: true,
};

describe('useProductCategoryStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  // =========================================================================
  // LIST & PAGINATION
  // =========================================================================
  it('fetchCategories() fills the list and pagination from meta', async () => {
    const store = useProductCategoryStore();
    const rows = [makeCategory(), makeCategory({ id: 2, name: 'Drink', parent_id: 1 })];

    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValueOnce({
      data: {
        data: rows,
        meta: { current_page: 2, last_page: 4, per_page: 15, total: 50 },
      },
    } as unknown as never);

    await store.fetchCategories({ page: 2, search: 'a' });

    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith({ page: 2, search: 'a' });
    expect(store.categories).toEqual(rows);
    expect(store.pagination).toEqual({
      current_page: 2,
      last_page: 4,
      per_page: 15,
      total: 50,
    });
    expect(store.errorMessage).toBeNull();
    expect(store.isLoading).toBe(false);
  });

  it('fetchCategories() keeps default pagination when meta is missing', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValueOnce({
      data: { data: [] },
    } as unknown as never);

    await store.fetchCategories();

    expect(store.categories).toEqual([]);
    expect(store.pagination.current_page).toBe(1);
    expect(store.pagination.total).toBe(0);
  });

  it('fetchCategories() surfaces API errors and resets loading', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.getCategories).mockRejectedValueOnce({
      response: { status: 500, data: { message: 'Server exploded' } },
    });

    await store.fetchCategories();

    expect(store.errorMessage).toBe('Server exploded');
    expect(store.errorStatus).toBe(500);
    expect(store.isLoading).toBe(false);
  });

  it('fetchAllCategories() requests all=true and stores options without touching pagination', async () => {
    const store = useProductCategoryStore();
    store.pagination.total = 12;
    const options = [makeCategory(), makeCategory({ id: 2, name: 'Drink' })];

    vi.mocked(catalogCategoryApi.getCategories).mockResolvedValueOnce({
      data: { data: options },
    } as unknown as never);

    await store.fetchAllCategories();

    expect(catalogCategoryApi.getCategories).toHaveBeenCalledWith({ all: 'true' });
    expect(store.allCategories).toEqual(options);
    expect(store.pagination.total).toBe(12);
  });

  it('keeps isLoading true until overlapping requests settle', async () => {
    const store = useProductCategoryStore();

    const deferred = <T,>() => {
      let resolve!: (value: T) => void;
      const promise = new Promise<T>((res) => {
        resolve = res;
      });
      return { promise, resolve };
    };

    const list = deferred<unknown>();
    const options = deferred<unknown>();

    vi.mocked(catalogCategoryApi.getCategories)
      .mockReturnValueOnce(list.promise)
      .mockReturnValueOnce(options.promise);

    const listCall = store.fetchCategories();
    const optionsCall = store.fetchAllCategories();
    expect(store.isLoading).toBe(true);

    list.resolve({ data: { data: [], meta: {} } });
    await listCall;
    expect(store.isLoading).toBe(true);

    options.resolve({ data: { data: [] } });
    await optionsCall;
    expect(store.isLoading).toBe(false);
  });

  // =========================================================================
  // CREATE / UPDATE
  // =========================================================================
  it('createCategory() returns the created row', async () => {
    const store = useProductCategoryStore();
    const created = makeCategory({ id: 10, ...payload });

    vi.mocked(catalogCategoryApi.createCategory).mockResolvedValueOnce({
      data: { data: created },
    } as unknown as never);

    const result = await store.createCategory(payload);

    expect(catalogCategoryApi.createCategory).toHaveBeenCalledWith(payload);
    expect(result).toEqual(created);
    expect(store.validationErrors).toEqual({});
  });

  it('createCategory() partitions 422 into validationErrors', async () => {
    const store = useProductCategoryStore();
    const errors = { parent_id: ['Categories can only be nested two levels deep.'] };

    vi.mocked(catalogCategoryApi.createCategory).mockRejectedValueOnce({
      response: { status: 422, data: { errors } },
    });

    const result = await store.createCategory(payload);

    expect(result).toBeNull();
    expect(store.validationErrors).toEqual(errors);
    expect(store.errorMessage).toBeNull();
  });

  it('createCategory() keeps a 409 message as a general error', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.createCategory).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'Duplicate slug' } },
    });

    const result = await store.createCategory(payload);

    expect(result).toBeNull();
    expect(store.errorMessage).toBe('Duplicate slug');
    expect(store.errorStatus).toBe(409);
    expect(store.validationErrors).toEqual({});
  });

  it('updateCategory() returns true on success', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.updateCategory).mockResolvedValueOnce({} as unknown as never);

    const ok = await store.updateCategory(7, payload);

    expect(catalogCategoryApi.updateCategory).toHaveBeenCalledWith(7, payload);
    expect(ok).toBe(true);
  });

  it('updateCategory() partitions 422 into validationErrors', async () => {
    const store = useProductCategoryStore();
    const errors = { parent_id: ['This category has subcategories.'] };

    vi.mocked(catalogCategoryApi.updateCategory).mockRejectedValueOnce({
      response: { status: 422, data: { errors } },
    });

    const ok = await store.updateCategory(7, payload);

    expect(ok).toBe(false);
    expect(store.validationErrors).toEqual(errors);
  });

  // =========================================================================
  // DELETE + 409 CONFLICT
  // =========================================================================
  it('deleteCategory() returns true on success', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.deleteCategory).mockResolvedValueOnce({} as unknown as never);

    await expect(store.deleteCategory(3)).resolves.toBe(true);
    expect(catalogCategoryApi.deleteCategory).toHaveBeenCalledWith(3);
  });

  it('deleteCategory() exposes the backend 409 message and status', async () => {
    const store = useProductCategoryStore();
    const message = 'Category Food still has subcategories. Move or delete them first.';

    vi.mocked(catalogCategoryApi.deleteCategory).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const ok = await store.deleteCategory(3);

    expect(ok).toBe(false);
    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe(message);
  });

  it('deleteCategory() falls back to a readable message on a bare 409', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.deleteCategory).mockRejectedValueOnce({
      response: { status: 409, data: {} },
    });

    await store.deleteCategory(3);

    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toContain('still in use');
  });

  // =========================================================================
  // HELPERS
  // =========================================================================
  it('clearErrors() resets error and validation state', async () => {
    const store = useProductCategoryStore();

    vi.mocked(catalogCategoryApi.deleteCategory).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'In use' } },
    });
    await store.deleteCategory(1);

    store.clearErrors();

    expect(store.errorMessage).toBeNull();
    expect(store.errorStatus).toBeNull();
    expect(store.validationErrors).toEqual({});
  });

  it('fetchCategoryById() returns the row and null on failure', async () => {
    const store = useProductCategoryStore();
    const row = makeCategory({ id: 5 });

    vi.mocked(catalogCategoryApi.getCategoryById).mockResolvedValueOnce({
      data: { data: row },
    } as unknown as never);
    await expect(store.fetchCategoryById(5)).resolves.toEqual(row);

    vi.mocked(catalogCategoryApi.getCategoryById).mockRejectedValueOnce({
      response: { status: 404, data: { message: 'Not found' } },
    });
    await expect(store.fetchCategoryById(99)).resolves.toBeNull();
    expect(store.errorMessage).toBe('Not found');
  });
});
