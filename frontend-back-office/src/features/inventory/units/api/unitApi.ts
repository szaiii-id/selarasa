import api from '@/shared/api/axios';
import type {
  UnitConversionFilters,
  UnitConversionPayload,
  UnitFilters,
  UnitPayload,
} from '../types/unit';

/**
 * ==========================================
 * SATUAN & KONVERSI API
 * ==========================================
 * Base path: /api/v1/backoffice/inventory (lihat backend/routes/api.php)
 */
export const unitApi = {
  // ------------------------------------------
  // UNITS
  // ------------------------------------------
  getUnits(params: UnitFilters = {}) {
    return api.get('/backoffice/inventory/units', { params });
  },

  getUnitById(id: number) {
    return api.get(`/backoffice/inventory/units/${id}`);
  },

  createUnit(payload: UnitPayload) {
    return api.post('/backoffice/inventory/units', payload);
  },

  updateUnit(id: number, payload: UnitPayload) {
    return api.put(`/backoffice/inventory/units/${id}`, payload);
  },

  deleteUnit(id: number) {
    return api.delete(`/backoffice/inventory/units/${id}`);
  },

  // ------------------------------------------
  // UNIT CONVERSIONS
  // ------------------------------------------
  getConversions(params: UnitConversionFilters = {}) {
    return api.get('/backoffice/inventory/unit-conversions', { params });
  },

  getConversionById(id: number) {
    return api.get(`/backoffice/inventory/unit-conversions/${id}`);
  },

  createConversion(payload: UnitConversionPayload) {
    return api.post('/backoffice/inventory/unit-conversions', payload);
  },

  updateConversion(id: number, payload: UnitConversionPayload) {
    return api.put(`/backoffice/inventory/unit-conversions/${id}`, payload);
  },

  deleteConversion(id: number) {
    return api.delete(`/backoffice/inventory/unit-conversions/${id}`);
  },

  // ------------------------------------------
  // MATERIAL CONTEXT
  // ------------------------------------------
  /**
   * Units yang valid untuk sebuah bahan beserta faktor ke satuan dasar.
   * Dipakai untuk dropdown Base / Purchase / Recipe Unit di form bahan.
   */
  getMaterialUnits(materialId: number) {
    return api.get(`/backoffice/inventory/materials/${materialId}/units`);
  },
};
