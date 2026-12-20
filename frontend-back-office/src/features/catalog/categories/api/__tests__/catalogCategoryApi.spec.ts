import { describe, it, expect, beforeEach, vi } from 'vitest';
import { catalogCategoryApi } from '../catalogCategoryApi';
import api from '@/shared/api/axios';
import type {
  ProductCategoryFilters,
  ProductCategoryPayload,
} from '@/features/catalog/categories/types/productCategory';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    delete: vi.fn(),
  },
}));

describe('catalogCategoryApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  // =========================================================================
  // ENDPOINT MAPPING
  // =========================================================================
  it('getCategories() hits the catalog endpoint with the given params', () => {
    const params: ProductCategoryFilters = {
      search: 'coffee',
      parent_id: 3,
      is_active: true,
      page: 2,
      per_page: 15,
    };

    catalogCategoryApi.getCategories(params);

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/product-categories', {
      params,
    });
  });

  it('getCategories() defaults to an empty params object', () => {
    catalogCategoryApi.getCategories();

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/product-categories', {
      params: {},
    });
  });

  it('getCategories() forwards the dropdown flag all="true"', () => {
    catalogCategoryApi.getCategories({ all: 'true' });

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/product-categories', {
      params: { all: 'true' },
    });
  });

  it('getCategoryById() hits the show endpoint', () => {
    catalogCategoryApi.getCategoryById(42);

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/product-categories/42');
  });

  it('createCategory() posts the payload', () => {
    const payload: ProductCategoryPayload = {
      name: 'Coffee',
      parent_id: null,
      sort_order: 0,
      is_active: true,
    };

    catalogCategoryApi.createCategory(payload);

    expect(api.post).toHaveBeenCalledWith(
      '/backoffice/catalog/product-categories',
      payload,
    );
  });

  it('updateCategory() puts the payload to the id endpoint', () => {
    const payload: ProductCategoryPayload = {
      name: 'Coffee & Tea',
      parent_id: 1,
      sort_order: 2,
      is_active: false,
    };

    catalogCategoryApi.updateCategory(7, payload);

    expect(api.put).toHaveBeenCalledWith(
      '/backoffice/catalog/product-categories/7',
      payload,
    );
  });

  it('deleteCategory() deletes the id endpoint', () => {
    catalogCategoryApi.deleteCategory(9);

    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/product-categories/9');
  });

  // =========================================================================
  // ERROR PROPAGATION
  // =========================================================================
  it('propagates axios errors untouched (409 handled by the store)', async () => {
    const conflict = { response: { status: 409, data: { message: 'In use' } } };
    vi.mocked(api.delete).mockRejectedValueOnce(conflict);

    await expect(catalogCategoryApi.deleteCategory(1)).rejects.toBe(conflict);
  });
});
