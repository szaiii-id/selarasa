import { describe, it, expect, beforeEach, vi } from 'vitest';
import { setActivePinia, createPinia } from 'pinia';
import { useUnitStore } from '../unitStore';
import { unitApi } from '../../api/unitApi';
import { inventoryApi } from '@/features/inventory/api/inventoryApi';
import type { Unit, UnitConversion } from '../../types/unit';

vi.mock('../../api/unitApi', () => ({
  unitApi: {
    getUnits: vi.fn(),
    getUnitById: vi.fn(),
    createUnit: vi.fn(),
    updateUnit: vi.fn(),
    deleteUnit: vi.fn(),
    getConversions: vi.fn(),
    getConversionById: vi.fn(),
    createConversion: vi.fn(),
    updateConversion: vi.fn(),
    deleteConversion: vi.fn(),
    getMaterialUnits: vi.fn(),
  },
}));

vi.mock('@/features/inventory/api/inventoryApi', () => ({
  inventoryApi: {
    getMovements: vi.fn(),
  },
}));

// ==========================================================
// FIXTURES
// ==========================================================
const unit = (overrides: Partial<Unit> = {}): Unit => ({
  id: 1,
  code: 'KG',
  name: 'Kilogram',
  dimension: 'mass',
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

const conversion = (overrides: Partial<UnitConversion> = {}): UnitConversion => ({
  id: 1,
  ingredient_id: null,
  scope: 'global',
  from_unit_id: 1,
  to_unit_id: 2,
  multiplier: '1000.0000',
  is_active: true,
  created_at: null,
  updated_at: null,
  ...overrides,
});

describe('useUnitStore', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.clearAllMocks();
  });

  // =========================================================================
  // UNITS
  // =========================================================================
  describe('Units', () => {
    it('[Happy Path] fetchUnits() mengisi units', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getUnits).mockResolvedValueOnce({
        data: { data: [unit(), unit({ id: 2, code: 'G' })] },
      } as unknown as never);

      await store.fetchUnits({ all: 'true' });

      expect(unitApi.getUnits).toHaveBeenCalledWith({ all: 'true' });
      expect(store.units).toHaveLength(2);
      expect(store.errorMessage).toBeNull();
      expect(store.isLoading).toBe(false);
    });

    it('[Happy Path] activeUnits hanya berisi satuan aktif', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getUnits).mockResolvedValueOnce({
        data: { data: [unit(), unit({ id: 2, is_active: false })] },
      } as unknown as never);

      await store.fetchUnits();

      expect(store.activeUnits).toHaveLength(1);
      expect(store.activeUnits[0]?.id).toBe(1);
    });

    it('[Negative Path] fetchUnits() mengisi errorMessage saat API gagal', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getUnits).mockRejectedValueOnce({
        response: { data: { message: 'Server error' } },
      });

      await store.fetchUnits();

      expect(store.errorMessage).toBe('Server error');
      expect(store.isLoading).toBe(false);
    });

    it('[Happy Path] createUnit() mengembalikan unit baru', async () => {
      const store = useUnitStore();
      const payload = { code: 'DUS', name: 'Dus', dimension: 'packaging' as const };
      vi.mocked(unitApi.createUnit).mockResolvedValueOnce({ data: { data: unit({ id: 9, code: 'DUS' }) } } as unknown as never);

      const result = await store.createUnit(payload);

      expect(unitApi.createUnit).toHaveBeenCalledWith(payload);
      expect(result?.code).toBe('DUS');
    });

    it('[422 Partition] createUnit() memilah error validasi', async () => {
      const store = useUnitStore();
      const errors = { code: ['This unit code already exists.'] };
      vi.mocked(unitApi.createUnit).mockRejectedValueOnce({
        response: { status: 422, data: { errors } },
      });

      const result = await store.createUnit({ code: 'KG', name: 'Kilogram', dimension: 'mass' });

      expect(result).toBeNull();
      expect(store.validationErrors).toEqual(errors);
      expect(store.errorMessage).toBeNull();
    });

    it('[409 Partition] updateUnit() mengisi errorMessage dari body konflik', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.updateUnit).mockRejectedValueOnce({
        response: {
          status: 409,
          data: { message: 'The unit cannot be deleted because it is in use.' },
        },
      });

      const success = await store.updateUnit(1, { code: 'KG', name: 'Kilogram', dimension: 'mass' });

      expect(success).toBe(false);
      expect(store.errorMessage).toBe('The unit cannot be deleted because it is in use.');
    });

    it('[409 Partition] updateUnit() menyimpan varian terdampak dan clearErrors() meresetnya', async () => {
      const store = useUnitStore();
      const affected = [
        {
          product_id: 1,
          product_name: 'Nasi Goreng',
          variant_id: 10,
          variant_sku: 'NASI-01-REG',
          variant_name: 'Regular',
        },
      ];

      vi.mocked(unitApi.updateUnit).mockRejectedValueOnce({
        response: {
          status: 409,
          data: { message: 'Satuan masih digunakan.', errors: { affected_variants: affected } },
        },
      });

      await store.updateUnit(1, { code: 'KG', name: 'Kilogram', dimension: 'mass' });

      expect(store.affectedVariants).toEqual(affected);

      store.clearErrors();

      expect(store.affectedVariants).toEqual([]);
    });

    it('[409 Partition] deleteUnit() gagal saat satuan masih dipakai', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.deleteUnit).mockRejectedValueOnce({
        response: { status: 409, data: { message: 'Unit is in use.' } },
      });

      const success = await store.deleteUnit(1);

      expect(success).toBe(false);
      expect(store.errorMessage).toBe('Unit is in use.');
    });

    it('[Happy Path] deleteUnit() sukses', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.deleteUnit).mockResolvedValueOnce({} as unknown as never);

      await expect(store.deleteUnit(1)).resolves.toBe(true);
    });
  });

  // =========================================================================
  // CONVERSIONS
  // =========================================================================
  describe('Conversions', () => {
    it('[Happy Path] fetchGlobalConversions() mengirim scope=global & all=true', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getConversions).mockResolvedValueOnce({ data: { data: [conversion()] } } as unknown as never);

      await store.fetchGlobalConversions();

      expect(unitApi.getConversions).toHaveBeenCalledWith({ scope: 'global', all: 'true' });
      expect(store.globalConversions).toHaveLength(1);
    });

    it('[Happy Path] fetchIngredientConversions() mengirim ingredient_id', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getConversions).mockResolvedValueOnce({
        data: { data: [conversion({ ingredient_id: 7, scope: 'ingredient' })] },
      } as unknown as never);

      await store.fetchIngredientConversions(7);

      expect(unitApi.getConversions).toHaveBeenCalledWith({ ingredient_id: 7, all: 'true' });
      expect(store.ingredientConversions).toHaveLength(1);
    });

    it('[Negative Path] fetchGlobalConversions() mengisi errorMessage', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getConversions).mockRejectedValueOnce({
        response: { data: { message: 'Forbidden' } },
      });

      await store.fetchGlobalConversions();

      expect(store.errorMessage).toBe('Forbidden');
    });

    it('[Happy Path] createConversion() mengembalikan konversi baru', async () => {
      const store = useUnitStore();
      const payload = { ingredient_id: null, from_unit_id: 1, to_unit_id: 2, multiplier: 1000 };
      vi.mocked(unitApi.createConversion).mockResolvedValueOnce({ data: { data: conversion() } } as unknown as never);

      const result = await store.createConversion(payload);

      expect(unitApi.createConversion).toHaveBeenCalledWith(payload);
      expect(result?.id).toBe(1);
    });

    it('[422 Partition] createConversion() menyimpan validationErrors', async () => {
      const store = useUnitStore();
      const errors = { to_unit_id: ['The source and target unit must be different.'] };
      vi.mocked(unitApi.createConversion).mockRejectedValueOnce({
        response: { status: 422, data: { errors } },
      });

      const result = await store.createConversion({ from_unit_id: 1, to_unit_id: 1, multiplier: 1 });

      expect(result).toBeNull();
      expect(store.validationErrors).toEqual(errors);
    });

    it('[Happy Path] updateConversion() dan deleteConversion() sukses', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.updateConversion).mockResolvedValueOnce({} as unknown as never);
      vi.mocked(unitApi.deleteConversion).mockResolvedValueOnce({} as unknown as never);

      await expect(store.updateConversion(1, { from_unit_id: 1, to_unit_id: 2, multiplier: 12 })).resolves.toBe(true);
      await expect(store.deleteConversion(1)).resolves.toBe(true);
    });
  });

  // =========================================================================
  // MATERIAL CONTEXT
  // =========================================================================
  describe('Material context', () => {
    it('[Happy Path] fetchMaterialContext() mengisi unit valid + flag movements', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getMaterialUnits).mockResolvedValueOnce({
        data: {
          data: [
            {
              id: 1,
              code: 'ML',
              name: 'Mililiter',
              dimension: 'volume',
              is_active: true,
              is_base_unit: true,
              is_default_purchase_unit: false,
              is_default_recipe_unit: false,
              factor_to_base: '1',
            },
          ],
        },
      } as unknown as never);
      vi.mocked(inventoryApi.getMovements).mockResolvedValueOnce({
        data: { data: [], meta: { total: 3 } },
      } as unknown as never);

      await store.fetchMaterialContext(5);

      expect(unitApi.getMaterialUnits).toHaveBeenCalledWith(5);
      expect(inventoryApi.getMovements).toHaveBeenCalledWith({ raw_material_id: 5, per_page: 1 });
      expect(store.materialUnits).toHaveLength(1);
      expect(store.baseUnitId).toBe(1);
      expect(store.materialHasMovements).toBe(true);
    });

    it('[Edge Case] movement gagal dicek → base unit tidak dikunci', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getMaterialUnits).mockResolvedValueOnce({ data: { data: [] } } as unknown as never);
      vi.mocked(inventoryApi.getMovements).mockRejectedValueOnce(new Error('network'));

      await store.fetchMaterialContext(5);

      expect(store.materialHasMovements).toBe(false);
      expect(store.errorMessage).toBeNull();
    });

    it('[Edge Case] daftar unit gagal dimuat → errorMessage + daftar kosong', async () => {
      const store = useUnitStore();
      vi.mocked(unitApi.getMaterialUnits).mockRejectedValueOnce({
        response: { data: { message: 'Material not found' } },
      });
      vi.mocked(inventoryApi.getMovements).mockResolvedValueOnce({ data: { data: [], meta: { total: 0 } } } as unknown as never);

      await store.fetchMaterialContext(5);

      expect(store.materialUnits).toEqual([]);
      expect(store.errorMessage).toBe('Material not found');
    });

    it('[Happy Path] clearMaterialContext() mereset konteks', async () => {
      const store = useUnitStore();
      store.materialUnits = [{ id: 1 } as unknown as never];
      store.materialHasMovements = true;

      store.clearMaterialContext();

      expect(store.materialUnits).toEqual([]);
      expect(store.materialHasMovements).toBe(false);
    });
  });
});
