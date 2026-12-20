
import api from '@/shared/api/axios';
import type { 
  RawMaterialCategoryPayload, 
  RawMaterialCategoryFilters,
  RawMaterialPayload, 
  RawMaterialFilters,
  StockMovementPayload, 
  StockMovementFilters 
} from '../types/inventory';

export const inventoryApi = {
  /**
   * ==========================================
   * RAW MATERIAL CATEGORIES
   * ==========================================
   */
  getCategories(params: RawMaterialCategoryFilters = {}) {
    return api.get('/backoffice/inventory/categories', { params });
  },

  getCategoryById(id: number) {
    return api.get(`/backoffice/inventory/categories/${id}`);
  },

  createCategory(payload: RawMaterialCategoryPayload) {
    return api.post('/backoffice/inventory/categories', payload);
  },

  updateCategory(id: number, payload: RawMaterialCategoryPayload) {
    return api.put(`/backoffice/inventory/categories/${id}`, payload);
  },

  deleteCategory(id: number) {
    return api.delete(`/backoffice/inventory/categories/${id}`);
  },

  /**
   * ==========================================
   * RAW MATERIALS
   * ==========================================
   */
  getMaterials(params: RawMaterialFilters = {}) {
    return api.get('/backoffice/inventory/materials', { params });
  },

  getMaterialById(id: number) {
    return api.get(`/backoffice/inventory/materials/${id}`);
  },

  createMaterial(payload: RawMaterialPayload) {
    return api.post('/backoffice/inventory/materials', payload);
  },

  /**
   * Updates or soft-deactivates a raw material.
   * (Destroy is strictly forbidden on the backend).
   */
  updateMaterial(id: number, payload: RawMaterialPayload) {
    return api.put(`/backoffice/inventory/materials/${id}`, payload);
  },

  /**
   * Total valuasi outlet default. Hanya admin/manager yang boleh memanggil.
   */
  getValuationSummary() {
    return api.get('/backoffice/inventory/valuation-summary');
  },

  /**
   * ==========================================
   * STOCK MOVEMENTS
   * ==========================================
   */
  getMovements(params: StockMovementFilters = {}) {
    return api.get('/backoffice/inventory/movements', { params });
  },

  /**
   * Simulates a movement without writing: conversion chain, balance, cost,
   * WAC, valuation and anomaly flags (POST /inventory/movements/preview).
   */
  previewMovement(payload: StockMovementPayload) {
    return api.post('/backoffice/inventory/movements/preview', payload);
  },

  /**
   * Records a new stock movement. The Idempotency-Key is mandatory: a retry
   * of the same submission must replay the original response instead of
   * writing a second movement.
   * (Update and Delete are strictly forbidden for audit integrity).
   */
  createMovement(payload: StockMovementPayload, idempotencyKey: string) {
    return api.post('/backoffice/inventory/movements', payload, {
      headers: { 'Idempotency-Key': idempotencyKey },
    });
  },

  /**
   * Menulis baris REVERSAL untuk satu movement. Idempotency-Key wajib agar
   * percobaan ulang tidak membalik dua kali.
   */
  reverseMovement(id: number, reason: string, idempotencyKey: string) {
    return api.post(
      `/backoffice/inventory/movements/${id}/reverse`,
      { reason },
      { headers: { 'Idempotency-Key': idempotencyKey } }
    );
  },
};