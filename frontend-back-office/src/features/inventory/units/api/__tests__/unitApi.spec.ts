import { describe, it, expect, beforeEach, vi } from 'vitest';
import { unitApi } from '../unitApi';
import api from '@/shared/api/axios';
import type {
  UnitConversionPayload,
  UnitPayload,
} from '../../types/unit';

vi.mock('@/shared/api/axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
    patch: vi.fn(),
    delete: vi.fn(),
  },
}));

describe('unitApi (endpoint & parameter mapping)', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  // =========================================================================
  // UNITS
  // =========================================================================
  describe('Units', () => {
    it('getUnits() memanggil endpoint GET dengan params', () => {
      const params = { all: 'true' as const, dimension: 'mass' as const };

      unitApi.getUnits(params);

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/units', { params });
    });

    it('getUnits() tanpa params memakai object kosong', () => {
      unitApi.getUnits();

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/units', { params: {} });
    });

    it('getUnitById() memakai path id', () => {
      unitApi.getUnitById(9);

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/units/9');
    });

    it('createUnit() memakai POST + payload', () => {
      const payload: UnitPayload = { code: 'DUS', name: 'Dus', dimension: 'packaging' };

      unitApi.createUnit(payload);

      expect(api.post).toHaveBeenCalledWith('/backoffice/inventory/units', payload);
    });

    it('updateUnit() memakai PUT + id + payload', () => {
      const payload: UnitPayload = { code: 'DUS', name: 'Dus Besar', dimension: 'packaging', is_active: false };

      unitApi.updateUnit(9, payload);

      expect(api.put).toHaveBeenCalledWith('/backoffice/inventory/units/9', payload);
    });

    it('deleteUnit() memakai DELETE + id', () => {
      unitApi.deleteUnit(9);

      expect(api.delete).toHaveBeenCalledWith('/backoffice/inventory/units/9');
    });
  });

  // =========================================================================
  // CONVERSIONS
  // =========================================================================
  describe('Unit Conversions', () => {
    it('getConversions() meneruskan filter scope global', () => {
      const params = { scope: 'global' as const, all: 'true' as const };

      unitApi.getConversions(params);

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/unit-conversions', { params });
    });

    it('getConversions() meneruskan filter ingredient_id', () => {
      const params = { ingredient_id: 7, all: 'true' as const };

      unitApi.getConversions(params);

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/unit-conversions', { params });
    });

    it('getConversionById() memakai path id', () => {
      unitApi.getConversionById(3);

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/unit-conversions/3');
    });

    it('createConversion() memakai POST + payload', () => {
      const payload: UnitConversionPayload = {
        ingredient_id: null,
        from_unit_id: 1,
        to_unit_id: 2,
        multiplier: 12,
      };

      unitApi.createConversion(payload);

      expect(api.post).toHaveBeenCalledWith('/backoffice/inventory/unit-conversions', payload);
    });

    it('updateConversion() memakai PUT + id + payload', () => {
      const payload: UnitConversionPayload = {
        from_unit_id: 1,
        to_unit_id: 2,
        multiplier: 10,
        is_active: false,
      };

      unitApi.updateConversion(3, payload);

      expect(api.put).toHaveBeenCalledWith('/backoffice/inventory/unit-conversions/3', payload);
    });

    it('deleteConversion() memakai DELETE + id', () => {
      unitApi.deleteConversion(3);

      expect(api.delete).toHaveBeenCalledWith('/backoffice/inventory/unit-conversions/3');
    });
  });

  // =========================================================================
  // MATERIAL UNITS
  // =========================================================================
  describe('Material Units', () => {
    it('getMaterialUnits() memakai endpoint materials/{id}/units', () => {
      unitApi.getMaterialUnits(42);

      expect(api.get).toHaveBeenCalledWith('/backoffice/inventory/materials/42/units');
    });
  });
});
