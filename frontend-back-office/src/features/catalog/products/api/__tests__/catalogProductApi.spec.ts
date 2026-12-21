import { describe, it, expect, vi, beforeEach } from 'vitest';
import { catalogProductApi } from '../catalogProductApi';
import api from '@/shared/api/axios';
import type { ProductPayload } from '../../types/product';

vi.mock('@/shared/api/axios', () => ({
  default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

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

describe('catalogProductApi', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(api.get).mockResolvedValue({} as never);
    vi.mocked(api.post).mockResolvedValue({} as never);
    vi.mocked(api.put).mockResolvedValue({} as never);
    vi.mocked(api.delete).mockResolvedValue({} as never);
  });

  it('hits the product endpoints with the expected verbs and params', () => {
    catalogProductApi.getProducts({ page: 2, search: 'nasi', stock_mode: 'recipe' });
    catalogProductApi.getProductById(7);
    catalogProductApi.createProduct(payload);
    catalogProductApi.updateProduct(7, { name: 'Nasi Goreng' });
    catalogProductApi.deleteProduct(7);

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/products', {
      params: { page: 2, search: 'nasi', stock_mode: 'recipe' },
    });
    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/products/7');
    expect(api.post).toHaveBeenCalledWith('/backoffice/catalog/products', payload);
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/products/7', {
      name: 'Nasi Goreng',
    });
    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/products/7');
  });

  it('uploads the image as multipart FormData with an explicit multipart Content-Type', () => {
    const file = new File(['x'], 'foto.png', { type: 'image/png' });

    catalogProductApi.uploadProductImage(4, file);

    const [url, body, config] = vi.mocked(api.post).mock.calls[0]!;
    expect(url).toBe('/backoffice/catalog/products/4/image');
    expect(body).toBeInstanceOf(FormData);
    expect((body as FormData).get('image')).toBe(file);
    expect(config).toEqual({ headers: { 'Content-Type': 'multipart/form-data' } });
  });

  it('deletes the image', () => {
    catalogProductApi.deleteProductImage(4);

    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/products/4/image');
  });

  it('hits the variant endpoints', () => {
    catalogProductApi.getVariants(4);
    catalogProductApi.createVariant(4, { name: 'Large', sku: 'L', default_price: '1.00' });
    catalogProductApi.updateVariant(4, 9, { is_default: true });
    catalogProductApi.deleteVariant(4, 9);

    expect(api.get).toHaveBeenCalledWith('/backoffice/catalog/products/4/variants');
    expect(api.post).toHaveBeenCalledWith('/backoffice/catalog/products/4/variants', {
      name: 'Large',
      sku: 'L',
      default_price: '1.00',
    });
    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/products/4/variants/9', {
      is_default: true,
    });
    expect(api.delete).toHaveBeenCalledWith('/backoffice/catalog/products/4/variants/9');
  });

  it('puts the outlet settings on the variant endpoint', () => {
    catalogProductApi.updateOutletSettings(9, {
      price: '28000.00',
      is_available: false,
      unavailable_reason: 'Out of stock',
    });

    expect(api.put).toHaveBeenCalledWith('/backoffice/catalog/variants/9/outlet-settings', {
      price: '28000.00',
      is_available: false,
      unavailable_reason: 'Out of stock',
    });
  });
});
