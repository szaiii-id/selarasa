export type SelfOrderRequestStatus =
  | 'pending_confirmation'
  | 'confirmed'
  | 'rejected'
  | 'expired'
  | 'cancelled';

export interface SelfOrderQrTable {
  table_id: number;
  code: string;
  name: string;
  is_active: boolean;
  qr_status: 'none' | 'active' | 'revoked';
  issued_at: string | null;
  revoked_at: string | null;
  last_scanned_at: string | null;
}

export interface GeneratedQr {
  table_id: number;
  token: string;
  public_url: string;
  issued_at: string | null;
}

export interface SelfOrderSetting {
  outlet_id: number;
  self_order_enabled: boolean;
  self_order_require_confirmation: boolean;
  self_order_sales_channel_id: number | null;
  max_pending_per_table: number;
  max_items_per_request: number;
  request_ttl_minutes: number;
  version: number;
  updated_by: string | null;
  updated_at: string | null;
}

export interface SelfOrderSettingPayload {
  expected_version: number;
  self_order_enabled: boolean;
  self_order_require_confirmation: boolean;
  self_order_sales_channel_id: number | null;
  max_pending_per_table: number;
  max_items_per_request: number;
  request_ttl_minutes: number;
}

export interface SelfOrderSalesChannelOption {
  id: number;
  code: string;
  name: string;
  channel_type: string;
  is_active: boolean;
}

export interface SelfOrderHistoryItem {
  id: number;
  request_code: string;
  status: SelfOrderRequestStatus;
  table_id: number;
  table_label: string | null;
  guest_name: string | null;
  order_note: string | null;
  subtotal: string;
  service_charge_amount: string;
  tax_amount: string;
  estimated_total: string;
  expires_at: string | null;
  open_bill_id: number | null;
  open_bill_round_no: number | null;
  reject_reason: string | null;
  reviewed_by: string | null;
  reviewed_at: string | null;
  created_at: string | null;
  items: Array<{
    name: string;
    variant_name: string | null;
    qty: number;
    unit_price: string;
    modifiers: Array<{ modifier_ref: string | null; name: string; price_delta: string }>;
    modifiers_total: string;
    line_total: string;
    item_note: string | null;
  }>;
}

export interface SelfOrderHistoryMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface SelfOrderHistoryFilters {
  status?: string;
  table_id?: number;
  search?: string;
  per_page?: number;
  page?: number;
}
