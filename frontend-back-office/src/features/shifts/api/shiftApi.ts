import api from '@/shared/api/axios';
import { newIdempotencyKey } from '@shared/utils/idempotencyKey';
import type { 
  CashMovementPayload,
  ForceClosePayload,
  MasterShift,
  PaymentSetting,
  ReconcilePayload,
  ReconciliationSetting,
} from '../types/shift';
import type { CashDrawerMovement, ShiftReconciliationReport, XReport } from '@shared/types/shiftReconciliation';

export const shiftApi = {
  // ==========================================
  // BACKOFFICE: CASHIER SHIFTS MANAGEMENT
  // ==========================================

  /**
   * Retrieves paginated cashier shift history based on provided filters.
   * Backend mendukung pagination dan filter.
   * 
   * @param {Record<string, unknown>} params - Query parameters (e.g., status, user_id, shift_id, per_page, page).
   */
  getCashierShifts(params: Record<string, unknown> = {}) {
    return api.get('/backoffice/cashier-shifts', { params });
  },

  /**
   * Forces a hanging shift to close (Manager/Admin override).
   * 
   * @param {number} id - The ID of the hanging cashier shift session.
   * @param {ForceClosePayload} payload - Closing balance and manager notes.
   */
  forceCloseShift(id: number, payload: ForceClosePayload) {
    return api.post(`/backoffice/cashier-shifts/${id}/force-close`, payload, {
      headers: { 'Idempotency-Key': newIdempotencyKey() },
    });
  },

  /**
   * Completes the physical count of a shift cut by a force close.
   */
  reconcileShift(id: number, payload: ReconcilePayload) {
    return api.post(`/backoffice/cashier-shifts/${id}/reconcile`, payload, {
      headers: { 'Idempotency-Key': newIdempotencyKey() },
    });
  },

  getCashMovements(id: number) {
    return api.get<{ data: CashDrawerMovement[] }>(`/backoffice/cashier-shifts/${id}/cash-movements`);
  },

  storeCashMovement(id: number, payload: CashMovementPayload) {
    return api.post(`/backoffice/cashier-shifts/${id}/cash-movements`, payload, {
      headers: { 'Idempotency-Key': newIdempotencyKey() },
    });
  },

  getXReport(id: number) {
    return api.get<{ data: XReport }>(`/backoffice/cashier-shifts/${id}/x-report`);
  },

  getZReport(id: number) {
    return api.get<{ data: ShiftReconciliationReport }>(`/backoffice/cashier-shifts/${id}/z-report`);
  },

  getPaymentSettings() {
    return api.get<{ data: PaymentSetting }>('/backoffice/payments/settings');
  },

  updatePaymentSettings(payload: Record<string, unknown>) {
    return api.put('/backoffice/payments/settings', payload);
  },

  getReconciliationSettings() {
    return api.get<{ data: ReconciliationSetting }>('/backoffice/cashier-shifts/reconciliation-settings');
  },

  updateReconciliationSettings(payload: Partial<ReconciliationSetting> & { expected_version: number }) {
    return api.put<{ data: ReconciliationSetting }>('/backoffice/cashier-shifts/reconciliation-settings', payload);
  },

  // ==========================================
  // BACKOFFICE: MASTER SHIFT DATA
  // ==========================================

  /**
   * Retrieves all master shifts.
   * NOTE: Backend TIDAK mendukung pagination/filter, langsung return semua data.
   */
  getShifts() {
    return api.get('/backoffice/shifts');
  },

  /**
   * Retrieves a list of active master shifts (commonly used for dropdowns).
   */
  getActiveShifts() {
    return api.get('/backoffice/shifts/active');
  },

  /**
   * Creates a new master shift.
   * 
   * @param {Partial<MasterShift>} payload - The master shift data payload.
   */
  createShift(payload: Partial<MasterShift>) {
    return api.post('/backoffice/shifts', payload);
  },

  /**
   * Updates an existing master shift.
   * 
   * @param {number} id - The master shift ID.
   * @param {Partial<MasterShift>} payload - The master shift data to update.
   */
  updateShift(id: number, payload: Partial<MasterShift>) {
    return api.put(`/backoffice/shifts/${id}`, payload);
  },

  /**
   * Deletes a master shift.
   * 
   * @param {number} id - The master shift ID.
   */
  deleteShift(id: number) {
    return api.delete(`/backoffice/shifts/${id}`);
  }
};