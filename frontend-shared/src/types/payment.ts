/**
 * Dynamic QRIS payment intent contracts shared by POS (and later BO).
 * Mirrors `/api/v1/pos/payment-intents*`.
 */

export type PaymentIntentStatus =
  | 'pending'
  | 'captured'
  | 'settled'
  | 'captured_unsettled'
  | 'failed'
  | 'expired'
  | 'cancelled';

export type PaymentIntentSourceType = 'direct_checkout' | 'open_bill' | 'order_payment';

export type QrisMode = 'manual_static' | 'dynamic_gateway' | 'both';

export interface PaymentIntent {
  uuid: string;
  source_type: PaymentIntentSourceType;
  status: PaymentIntentStatus;
  provider: string;
  payment_method: string;
  amount: string;
  captured_amount: string | null;
  merchant_order_id: string;
  open_bill_id: number | null;
  order_id?: number | null;
  qr_string: string | null;
  qr_image_url: string | null;
  expires_at: string | null;
  provider_expires_at: string | null;
  failure_reason: string | null;
  unsettled_reason: string | null;
  settled_order_id: number | null;
  last_polled_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface CreateDirectPaymentIntentPayload {
  source_type: 'direct_checkout';
  sales_channel_id: number;
  expected_grand_total: string;
  customer_note?: string | null;
  items: Array<{
    variant_id: number;
    quantity: number;
    selected_option_ids?: number[];
    notes?: string | null;
  }>;
}

export interface CreateOpenBillPaymentIntentPayload {
  source_type: 'open_bill';
  open_bill_id: number;
  expected_bill_version: number;
}

export type CreatePaymentIntentPayload =
  | CreateDirectPaymentIntentPayload
  | CreateOpenBillPaymentIntentPayload;

export interface OpenBillPaymentIntentContext {
  uuid: string;
  status: PaymentIntentStatus;
  amount: string;
  captured_amount: string | null;
  expires_at: string;
  unsettled_reason: string | null;
}

export interface PendingShiftPaymentIntent {
  uuid: string;
  status: PaymentIntentStatus;
  amount: string;
  captured_amount: string | null;
  merchant_order_id: string;
  expires_at: string;
}

export interface PaymentMdrRate {
  id: number;
  outlet_id: number | null;
  provider: 'sandbox' | 'midtrans';
  payment_method: 'qris';
  min_amount: string;
  max_amount: string | null;
  percent_rate: string;
  fixed_fee: string;
  fee_bearer: 'merchant';
  effective_from: string;
  effective_to: string | null;
  created_by_user_id: string;
  notes: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface PaymentMdrRatePayload {
  outlet_id?: number | null;
  provider: 'sandbox' | 'midtrans';
  payment_method?: 'qris';
  min_amount: string;
  max_amount?: string | null;
  percent_rate: string;
  fixed_fee: string;
  effective_from: string;
  effective_to?: string | null;
  notes?: string | null;
}

export type PaymentSettlementMatchStatus =
  | 'matched'
  | 'amount_mismatch'
  | 'mdr_mismatch'
  | 'missing_in_pos'
  | 'missing_in_provider';

export interface PaymentSettlementLine {
  id: number;
  merchant_order_id: string;
  external_payment_id: string | null;
  payment_intent_id: number | null;
  provider_gross_amount: string;
  provider_mdr_amount: string;
  provider_net_amount: string;
  provider_settled_at: string | null;
  match_status: PaymentSettlementMatchStatus;
  resolved_at: string | null;
  resolved_by_user_id: string | null;
  resolution_note: string | null;
}

export interface PaymentSettlementBatch {
  id: number;
  outlet_id: number | null;
  provider: 'sandbox' | 'midtrans';
  settlement_date: string;
  source_filename: string;
  file_sha256: string;
  provider_gross_total: string;
  provider_mdr_total: string;
  provider_net_total: string;
  matched_count: number;
  mismatch_count: number;
  uploaded_by_user_id: string;
  created_at: string | null;
  lines?: PaymentSettlementLine[];
}

export interface PaymentMdrRateListResponse {
  data: PaymentMdrRate[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export interface PaymentSettlementListResponse {
  data: PaymentSettlementBatch[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}

export type PaymentRefundStatus =
  | 'requested'
  | 'processing'
  | 'succeeded'
  | 'failed'
  | 'manual_refund_required';

export type PaymentIntentRefundStatus =
  | 'none'
  | 'manual_refund_required'
  | 'processing'
  | 'partially_refunded'
  | 'refunded';

export interface PaymentRefundItem {
  id: number;
  order_item_id: number;
  quantity: number;
  amount: string;
}

export interface PaymentRefund {
  uuid: string;
  outlet_id: number;
  payment_intent_id: number;
  payment_intent_uuid?: string;
  order_id: number | null;
  provider: string;
  refund_type: 'full' | 'partial';
  amount: string;
  reason: string;
  status: PaymentRefundStatus;
  resolution_mode: 'api' | 'manual' | null;
  refund_key: string;
  provider_refund_id: string | null;
  requested_by_user_id: string;
  approved_by_user_id: string | null;
  manual_reference: string | null;
  manual_settled_at: string | null;
  manual_settled_by_user_id: string | null;
  manual_note: string | null;
  failure_code: string | null;
  failure_message: string | null;
  sync_attempts: number;
  last_synced_at: string | null;
  succeeded_at: string | null;
  created_at: string | null;
  updated_at: string | null;
  items?: PaymentRefundItem[];
}

export interface PaymentIntentBackOffice {
  uuid: string;
  outlet_id: number;
  source_type: PaymentIntentSourceType;
  status: PaymentIntentStatus;
  provider: string;
  payment_method: string;
  merchant_order_id: string;
  external_payment_id: string | null;
  amount: string;
  captured_amount: string | null;
  estimated_mdr_amount: string | null;
  actual_mdr_amount: string | null;
  open_bill_id: number | null;
  order_id?: number | null;
  settled_order_id: number | null;
  settled_after_shift_close: boolean;
  unsettled_reason: string | null;
  unsettled_detail: string | null;
  unsettled_resolved_at: string | null;
  unsettled_resolved_by_user_id: string | null;
  unsettled_resolution_note: string | null;
  failure_reason: string | null;
  refund_status: PaymentIntentRefundStatus;
  refund_succeeded_total: string;
  refund_outstanding_total: string;
  expires_at: string | null;
  provider_expires_at: string | null;
  captured_at: string | null;
  settled_at: string | null;
  created_by_user_id: string;
  created_at: string | null;
  updated_at: string | null;
  refunds?: PaymentRefund[];
}

export interface PaymentIntentBackOfficeListResponse {
  data: PaymentIntentBackOffice[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
}
