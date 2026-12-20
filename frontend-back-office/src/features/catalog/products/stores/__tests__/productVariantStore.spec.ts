import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useProductVariantStore } from '../productVariantStore';
import { catalogProductApi } from '@/features/catalog/products/api/catalogProductApi';
import type { ProductVariant } from '@/features/catalog/products/types/product';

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
    updateOutletSettings: vi.fn(),
  },
}));

const makeVariant = (overrides: Partial<ProductVariant> = {}): ProductVariant => ({
  id: 1,
  product_id: 4,
  name: 'Default',
  sku: 'NASI-DEFAULT',
  default_price: '28000.00',
  is_default: true,
  is_active: true,
  effectively_available: true,
  outlet_settings: [],
  sort_order: 0,
  created_at: null,
  updated_at: null,
  ...overrides,
});

describe('useProductVariantStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  it('fetchVariants() loads the variants of a product', async () => {
    const store = useProductVariantStore();
    const rows = [makeVariant(), makeVariant({ id: 2, name: 'Large', is_default: false })];

    vi.mocked(catalogProductApi.getVariants).mockResolvedValueOnce({
      data: { data: rows },
    } as never);

    await store.fetchVariants(4);

    expect(catalogProductApi.getVariants).toHaveBeenCalledWith(4);
    expect(store.variants).toEqual(rows);
  });

  it('clearVariants() drops the loaded rows', async () => {
    const store = useProductVariantStore();

    vi.mocked(catalogProductApi.getVariants).mockResolvedValueOnce({
      data: { data: [makeVariant()] },
    } as never);
    await store.fetchVariants(4);
    expect(store.variants).toHaveLength(1);

    store.clearVariants();

    expect(store.variants).toEqual([]);
  });

  it('createVariant() returns true on success', async () => {
    const store = useProductVariantStore();
    vi.mocked(catalogProductApi.createVariant).mockResolvedValueOnce({} as never);

    const ok = await store.createVariant(4, {
      name: 'Large',
      sku: 'NASI-L',
      default_price: '30000.00',
    });

    expect(ok).toBe(true);
    expect(catalogProductApi.createVariant).toHaveBeenCalledWith(4, {
      name: 'Large',
      sku: 'NASI-L',
      default_price: '30000.00',
    });
  });

  it('updateVariant() exposes a 409 conflict clearly', async () => {
    const store = useProductVariantStore();
    const message =
      'The default variant cannot be removed or deactivated. Transfer the default flag first.';

    vi.mocked(catalogProductApi.updateVariant).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const ok = await store.updateVariant(4, 1, { is_active: false });

    expect(ok).toBe(false);
    expect(store.errorStatus).toBe(409);
    expect(store.errorMessage).toBe(message);
  });

  it('updateVariant() partitions a 422 into validationErrors', async () => {
    const store = useProductVariantStore();
    const errors = { sku: ['This variant SKU is already in use.'] };

    vi.mocked(catalogProductApi.updateVariant).mockRejectedValueOnce({
      response: { status: 422, data: { errors } },
    });

    const ok = await store.updateVariant(4, 1, { sku: 'DUP' });

    expect(ok).toBe(false);
    expect(store.validationErrors).toEqual(errors);
  });

  it('deleteVariant() exposes the 409 guard for the default variant', async () => {
    const store = useProductVariantStore();
    const message = 'The default variant cannot be removed or deactivated. Transfer the default flag first.';

    vi.mocked(catalogProductApi.deleteVariant).mockRejectedValueOnce({
      response: { status: 409, data: { message } },
    });

    const ok = await store.deleteVariant(4, 1);

    expect(ok).toBe(false);
    expect(store.errorMessage).toBe(message);
  });

  it('updateOutletSettings() sends the payload and returns true', async () => {
    const store = useProductVariantStore();
    const payload = {
      price: '28000.00',
      is_available: true,
      unavailable_reason: null,
    };

    vi.mocked(catalogProductApi.updateOutletSettings).mockResolvedValueOnce({} as never);

    const ok = await store.updateOutletSettings(1, payload);

    expect(ok).toBe(true);
    expect(catalogProductApi.updateOutletSettings).toHaveBeenCalledWith(1, payload);
  });

  it('updateOutletSettings() partitions a 422 into validationErrors', async () => {
    const store = useProductVariantStore();
    const errors = { price: ['The price must be a positive amount with at most two decimals.'] };

    vi.mocked(catalogProductApi.updateOutletSettings).mockRejectedValueOnce({
      response: { status: 422, data: { errors } },
    });

    const ok = await store.updateOutletSettings(1, {
      price: '10.999',
      is_available: true,
      unavailable_reason: null,
    });

    expect(ok).toBe(false);
    expect(store.validationErrors).toEqual(errors);
  });

  it('updateOutletSettings() exposes a 403 as a general error', async () => {
    const store = useProductVariantStore();
    const message = 'This action is unauthorized.';

    vi.mocked(catalogProductApi.updateOutletSettings).mockRejectedValueOnce({
      response: { status: 403, data: { message } },
    });

    const ok = await store.updateOutletSettings(1, {
      price: '28000.00',
      is_available: true,
      unavailable_reason: null,
    });

    expect(ok).toBe(false);
    expect(store.errorStatus).toBe(403);
    expect(store.errorMessage).toBe(message);
  });

  it('clearErrors() resets the error channels', async () => {
    const store = useProductVariantStore();

    vi.mocked(catalogProductApi.deleteVariant).mockRejectedValueOnce({
      response: { status: 409, data: { message: 'In use' } },
    });
    await store.deleteVariant(4, 1);

    store.clearErrors();

    expect(store.errorMessage).toBeNull();
    expect(store.errorStatus).toBeNull();
    expect(store.validationErrors).toEqual({});
  });
});
