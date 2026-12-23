/**
 * Shift reconciliation contracts shared by the POS and Back Office.
 * Mirrors the Z-Report / X-Report / cash drawer payloads of
 * PRD-SR-SHF-002. Money is always a 2-decimal bcmath string.
 */

export type VarianceStatus = 'short' | 'over' | 'balanced';

export interface HandoverSegment {
  handover_id: number | null;
  from_user_id: string | null;
  to_user_id: string | null;
  period_start: string;
  period_end: string;
  opening_balance: string;
  cash_sales: string;
  in_shift_void_cash: string;
  cash_in: string;
  cash_out: string;
  net: string;
  expected_balance: string;
  counted_amount: string | null;
  variance: string | null;
}

export interface ChannelBreakdownRow {
  channel_code: string;
  payment_method: string;
  order_count: number;
  completed_total: string;
}

export interface PostCloseVoidOrder {
  order_id: number;
  order_number: string;
  payment_method: string | null;
  grand_total: string;
  voided_at: string | null;
  void_reason: string;
}

export interface PaymentMethodBreakdownRow {
  payment_method: string;
  tender_count: number;
  amount_total: string;
  voided_tender_count: number;
  voided_amount_total: string;
}

export interface PostCloseVoids {
  has_post_close_void: boolean;
  cash_order_count: number;
  cash_total: string;
  non_cash_direct_total: string;
  aggregator_total: string;
  net_cash_sales_after_post_close_void: string;
  orders: PostCloseVoidOrder[];
}

export interface ShiftReconciliationReport {
  id: number;
  shift_id: number;
  outlet_id: number;
  reconciliation_type: string;
  blind_close_applied: boolean;
  requires_variance_note: boolean;
  variance_note?: string | null;
  variance_status: VarianceStatus | null;
  opening_balance: string;
  cash_sales_gross: string;
  in_shift_void_cash_total: string;
  aggregator_sales_total: string;
  in_shift_void_aggregator_total: string;
  cash_in_total: string;
  cash_out_total: string;
  expected_balance: string;
  closing_balance: string;
  variance: string;
  cash_rounding_total: string;
  non_cash_direct_sales_total: string;
  in_shift_void_non_cash_direct_total: string;
  payment_method_breakdown: PaymentMethodBreakdownRow[];
  order_count_completed: number;
  order_count_voided_in_shift: number;
  cash_movement_count: number;
  reversal_count: number;
  channel_breakdown: ChannelBreakdownRow[];
  handover_segments: HandoverSegment[];
  denomination_breakdown: Record<string, number> | null;
  post_close_voids?: PostCloseVoids;
  shift_ended_at: string;
  reconciled_at: string;
}

export interface XReport {
  shift_id: number;
  outlet_id: number;
  generated_at: string;
  status: string;
  reconciliation_status: string;
  opening_balance: string;
  cash_sales_gross: string;
  in_shift_void_cash_total: string;
  aggregator_sales_total: string;
  in_shift_void_aggregator_total: string;
  cash_in_total: string;
  cash_out_total: string;
  expected_balance: string;
  cash_rounding_total: string;
  non_cash_direct_sales_total: string;
  in_shift_void_non_cash_direct_total: string;
  payment_method_breakdown: PaymentMethodBreakdownRow[];
  order_count_completed: number;
  order_count_voided_in_shift: number;
  cash_movement_count: number;
  reversal_count: number;
  channel_breakdown: ChannelBreakdownRow[];
  handover_segments: HandoverSegment[];
}

export type CashDrawerMovementType = 'CASH_IN' | 'CASH_OUT';

export interface CashDrawerMovement {
  id: number;
  cashier_shift_id: number;
  type: CashDrawerMovementType;
  category: string;
  amount: string;
  reason: string;
  reference_note: string | null;
  reverses_movement_id: number | null;
  approved_by_user_id: string | null;
  occurred_at: string;
  created_at: string;
  created_by?: { id: string; name: string } | null;
  approved_by?: { id: string; name: string } | null;
}

export interface ReconciliationPolicy {
  cash_out_approval_threshold: string;
  blind_close_enabled: boolean;
  enforce_cash_out_balance_guard: boolean;
}
