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
