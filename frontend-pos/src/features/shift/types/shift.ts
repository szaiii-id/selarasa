import type {
  CashDrawerMovement,
  ReconciliationPolicy,
  ShiftReconciliationReport,
  XReport,
} from '@shared/types/shiftReconciliation';

export type ShiftStatus = 'open' | 'closed';

export type ReconciliationStatus = 'open' | 'pending_count' | 'reconciled' | 'legacy_unreconciled';

export interface User {
  id: string;
  name: string;
  username: string;
  role?: string;
  is_active?: boolean;
}

export interface MasterShift {
  id: number;
  name: string;
  start_time: string;
  end_time: string;
  is_active: boolean;
  created_at?: string;
  updated_at?: string;
}

export interface HandoverRecord {
  id: number;
  from_user_id: string;
  to_user_id: string;
  amount_counted: string;
  expected_at_handover?: string | null;
  variance_at_handover?: string | null;
  blind_close_applied?: boolean;
  denomination_breakdown?: Record<string, number> | null;
  notes: string | null;
  counted_at?: string | null;
  created_at?: string | null;
  from_user?: { id?: string; name?: string };
  to_user?: { id?: string; name?: string };
}

export interface CashierShift {
  id: number;
  outlet_id?: number;
  user_id: string;
  shift_id: number;
  opening_balance: string;
  closing_balance: string | null;
  expected_balance: string | null;
  variance: string | null;
  status: ShiftStatus;
  version: number;
  reconciliation_status: ReconciliationStatus;
  open_bills_count?: number;
  notes: string | null;
  started_at: string;
  ended_at: string | null;
  shift?: MasterShift;
  user?: User;
  closed_by_user?: User;
  handovers?: HandoverRecord[];
  reconciliation?: ShiftReconciliationReport | null;
}

export interface StartShiftPayload {
  shift_id: number;
  opening_balance: number;
  pin_code: string;
  notes?: string;
  outlet_id?: number;
}

export interface CloseShiftPayload {
  expected_version: number;
  closing_balance: string;
  pin_code: string;
  denomination_breakdown?: Record<number, number> | null;
  closing_note?: string | null;
  idempotency_key?: string;
}

export interface HandoverShiftPayload {
  to_user_id: string;
  to_user_pin: string;
  pin_code: string;
  amount_counted: string;
  denomination_breakdown?: Record<number, number> | null;
  notes?: string | null;
}

export interface CashMovementPayload {
  type: 'CASH_IN' | 'CASH_OUT';
  category: string;
  amount: string;
  reason: string;
  reference_note?: string | null;
  approval_username?: string | null;
  approval_pin?: string | null;
}

export interface ReverseCashMovementPayload {
  reason: string;
  approval_username?: string | null;
  approval_pin?: string | null;
}

export interface CurrentShiftResponse {
  message: string;
  data: CashierShift | null;
  reconciliation_policy?: ReconciliationPolicy;
}

export type { CashDrawerMovement, XReport, ShiftReconciliationReport };
