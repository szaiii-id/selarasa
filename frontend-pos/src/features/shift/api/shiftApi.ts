import api from '@/shared/api/axios';
import type { 
  CashierShift, 
  CashMovementPayload,
  CurrentShiftResponse,
  StartShiftPayload, 
  CloseShiftPayload, 
  HandoverShiftPayload,
  MasterShift,
  ReverseCashMovementPayload,
  User,
} from '@/features/shift/types/shift';
import type { CashDrawerMovement, ShiftReconciliationReport, XReport } from '@shared/types/shiftReconciliation';

export const shiftApi = {
  getCurrentPosShift() {
    return api.get<CurrentShiftResponse>('/pos/shifts/current');
  },

  startPosShift(payload: StartShiftPayload) {
    return api.post<{ data: CashierShift }>('/pos/shifts/start', payload);
  },

  closePosShift(id: number, payload: CloseShiftPayload) {
    const url = `/pos/shifts/${id}/close`;

    if (payload.idempotency_key) {
      return api.post<{ data: CashierShift }>(url, payload, {
        headers: { 'Idempotency-Key': payload.idempotency_key },
      });
    }

    return api.post<{ data: CashierShift }>(url, payload);
  },

  handoverPosShift(id: number, payload: HandoverShiftPayload) {
    return api.post<{ data: CashierShift }>(`/pos/shifts/${id}/handover`, payload);
  },

  getCashMovements() {
    return api.get<{ data: CashDrawerMovement[] }>('/pos/shifts/current/cash-movements');
  },

  storeCashMovement(payload: CashMovementPayload) {
    return api.post<{ data: CashDrawerMovement }>('/pos/shifts/current/cash-movements', payload);
  },

  reverseCashMovement(movementId: number, payload: ReverseCashMovementPayload) {
    return api.post<{ data: CashDrawerMovement }>(
      `/pos/shifts/current/cash-movements/${movementId}/reverse`,
      payload,
    );
  },

  getXReport(payload: { approval_username?: string | null; approval_pin?: string | null } = {}) {
    return api.post<{ data: XReport }>('/pos/shifts/current/x-report', payload);
  },

  getZReport(shiftId: number) {
    return api.get<{ data: ShiftReconciliationReport }>(`/pos/shifts/${shiftId}/z-report`);
  },

  submitClosingNote(shiftId: number, closingNote: string) {
    return api.post(`/pos/shifts/${shiftId}/closing-note`, { closing_note: closingNote });
  },

  getActiveMasterShifts(outletId?: number) {
    if (outletId === undefined) {
      return api.get<{ data: MasterShift[] }>('/pos/master-shifts');
    }
    return api.get<{ data: MasterShift[] }>('/pos/master-shifts', { params: { outlet_id: outletId } });
  },

  getActiveCashiers() {
    return api.get<{ data: User[] }>('/pos/active-cashiers');
  }
};