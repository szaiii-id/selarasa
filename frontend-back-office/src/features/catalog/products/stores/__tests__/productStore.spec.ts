import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useProductStore } from '../productStore';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import type { Product, ProductPayload } from '@/features/catalog/products/types/product';

vi.mock('@/features/catalog/products/api/catalogProductApi', () => ({
  catalogProductApi: {
    getProducts: vi.fn(),
    getProductById: vi.fn(),
    createProduct: vi.fn(),
    updateProduct: vi.fn(),
    deleteProduct: vi.fn(),
    uploadProductImage: vi.fn(),
    deleteProductImage: vi.fn(),
    getVariants: vi.fn(),
    createVariant: vi.fn(),
    updateVariant: vi.fn(),
    deleteVariant: vi.fn(),
  },
}));

const makeProduct = (overrides: Partial<Product> = {}): Product => ({
  id: 1,
  category_id: 1,
  name: 'Nasi Goreng',
  sku: 'NASI-01',
  stock_mode: 'recipe',
  is_taxable: true,
  is_service_chargeable: true,
  is_active: true,
  effectively_available: true,
  sort_order: 0,
  description: null,
  image_url: null,
  created_at: '2026-12-20T10:00:00+00:00',
  updated_at: '2026-12-20T10:00:00+00:00',
  ...overrides,
});

const payload: ProductPayload = {
  category_id: 1,
  name: 'Nasi Goreng',
  sku: 'NASI-01',
  stock_mode: 'recipe',
  is_taxable: true,
  is_service_chargeable: true,
  is_active: true,
  sort_order: 0,
  description: null,
  default_price: '28000.00',
};

describe('useProductStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  // =========================================================================
  // LIST & PAGINATION
  // =========================================================================
  it('fetchProducts() fills the list and pagination from meta', async () => {
    const store = useProductStore();
    const rows = [makeProduct(), makeProduct({ id: 2, name: 'Es Teh' })];

    vi.mocked(catalogProductApi.getProducts).mockResolvedValueOnce({
      data: {
        data: rows,
        meta: { current_page: 2, last_page: 4, per_page: 15, total: 50 },
      },
    } as never);

    await store.fetchProducts({ page: 2, search: 'nasi' });

    expect(catalogProductApi.getProducts).toHaveBeenCalledWith({ page: 2, search: 'nasi' });
    expect(store.products).toEqual(rows);
    expect(store.pagination).toEqual({
      current_page: 2,
      last_page: 4,
      per_page: 15,
      total: 50,
    });
    expect(store.isLoading).toBe(false);
  });

  it('fetchProducts() surfaces API errors and resets loading', async () => {
    const store = useProductStore();

    vi.mocked(catalogProductApi.getProducts).mockRejectedValueOnce({
      response: { status: 500, data: { message: 'Server exploded' } },
    });

    await store.fetchProducts();

    expect(store.errorMessage).toBe('Server exploded');
    expect(store.errorStatus).toBe(500);
    expect(store.isLoading).toBe(false);
  });

  // =========================================================================
  // SAVE (CREATE / UPDATE + IMAGE)
  // =========================================================================
  it('saveProduct() creates the product, then uploads the staged image', async () => {
    const store = useProductStore();
    const file = new File(['x'], 'foto.png', { type: 'image/png' });

    vi.mocked(catalogProductApi.createProduct).mockResolvedValueOnce({
      data: { data: { id: 9, image_url: null } },
    } as never);
    vi.mocked(catalogProductApi.uploadProductImage).mockResolvedValueOnce({
      data: { data: { image_url: 'http://cdn/products/foto.png' } },
    } as never);

    const result = await store.saveProduct(null, payload, { file, remove: false });

    expect(catalogProductApi.createProduct).toHaveBeenCalledWith(payload);
    expect(catalogProductApi.uploadProductImage).toHaveBeenCalledWith(9, file);
    expect(result).toEqual({ ok: true, imageError: null });
  });

  it('saveProduct() updates an existing product and deletes its image', async () => {
    const store = useProductStore();

    vi.mocked(catalogProductApi.updateProduct).mockResolvedValueOnce({
      data: { data: { id: 3, image_url: 'http://cdn/old.png' } },
    } as never);
    vi.mocked(catalogProductApi.deleteProductImage).mockResolvedValueOnce({
      data: { data: { image_url: null } },
    } as never);

    const result = await store.saveProduct(3, payload, { file: null, remove: true });

    expect(catalogProductApi.updateProduct).toHaveBeenCalledWith(3, payload);
    expect(catalogProductApi.deleteProductImage).toHaveBeenCalledWith(3);
    expect(result).toEqual({ ok: true, imageError: null });
  });

  it('saveProduct() keeps the save when only the image fails', async () => {
    const store = useProductStore();

    vi.mocked(catalogProductApi.createProduct).mockResolvedValueOnce({
      data: { data: { id: 9 } },
    } as never);
    vi.mocked(catalogProductApi.uploadProductImage).mockRejectedValueOnce({
      response: { status: 422, data: { errors: { image: ['The image is too large.'] } } },
    });

    const result = await store.saveProduct(null, payload, {
      file: new File(['x'], 'big.png', { type: 'image/png' }),
      remove: false,
    });

    expect(result.ok).toBe(true);
    expect(result.imageError).toBe('The product photo could not be uploaded.');
  });

  it('saveProduct() partitions a 422 into validationErrors', async () => {
    const store = useProductStore();
    const errors = { sku: ['This SKU is already assigned to another product.'] };

    vi.mocked(catalogProductApi.createProduct).mockRejectedValueOnce({
      response: { status: 422, data: { errors } },
    });

    const result = await store.saveProduct(null, payload);

    expect(result.ok).toBe(false);
    expect(store.validationErrors).toEqual(errors);
    expect(store.errorMessage).toBeNull();
  });

  it('saveProduct() keeps a 409 message as a general error', async () => {
    const store = useProductStore();
    const message = 'Another request used the same variant SKU at the same time.';

    vi.mocked(catalogProductApi.updateProduct).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const result = await store.saveProduct(1, payload);

    expect(result.ok).toBe(false);
    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe(message);
  });

  it('saveProduct() captures the affected variants of a stock_mode 409', async () => {
    const store = useProductStore();
    const affected = [
      {
        product_id: 1,
        product_name: 'Nasi Goreng',
        variant_id: 10,
        variant_sku: 'NASI-01-REG',
        variant_name: 'Regular',
      },
    ];

    vi.mocked(catalogProductApi.updateProduct).mockRejectedValueOnce({
      response: {
        status: 409,
        data: {
          message: 'Mode stok tidak dapat diubah menjadi none karena masih ada resep menu aktif.',
          errors: { affected_variants: affected },
        },
      },
    });

    const result = await store.saveProduct(1, { ...payload, stock_mode: 'none' });

    expect(result.ok).toBe(false);
    expect(store.affectedVariants).toEqual(affected);

    store.clearErrors();

    expect(store.affectedVariants).toEqual([]);
  });

  // =========================================================================
  // DELETE + 409 CONFLICT
  // =========================================================================
  it('deleteProduct() returns true on success', async () => {
    const store = useProductStore();
    vi.mocked(catalogProductApi.deleteProduct).mockResolvedValueOnce({} as never);

    await expect(store.deleteProduct(3)).resolves.toBe(true);
    expect(catalogProductApi.deleteProduct).toHaveBeenCalledWith(3);
  });

  it('deleteProduct() exposes the backend 409 message and status', async () => {
    const store = useProductStore();
    const message = 'This product still has sale history.';

    vi.mocked(catalogProductApi.deleteProduct).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const ok = await store.deleteProduct(3);

    expect(ok).toBe(false);
    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe(message);
  });

  it('clearErrors() resets error and validation state', async () => {
    const store = useProductStore();

    vi.mocked(catalogProductApi.deleteProduct).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'In use' } },
    });
    await store.deleteProduct(1);

    store.clearErrors();

    expect(store.errorMessage).toBeNull();
    expect(store.errorStatus).toBeNull();
    expect(store.validationErrors).toEqual({});
  });
});
