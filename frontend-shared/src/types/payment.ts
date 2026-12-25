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

export type PaymentIntentSourceType = 'direct_checkout' | 'open_bill';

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
