export type SelfOrderRequestStatus =
  | 'pending_confirmation'
  | 'confirmed'
  | 'rejected'
  | 'expired'
  | 'cancelled';

export interface SelfOrderOutletInfo {
  display_name: string;
}

export interface SelfOrderModifierOption {
  modifier_ref: string;
  name: string;
  price_delta: string;
  is_available: boolean;
}

export interface SelfOrderModifierGroup {
  modifier_group_ref: string;
  name: string;
  selection_type: string;
  min_select: number;
  max_select: number;
  options: SelfOrderModifierOption[];
}

export interface SelfOrderVariant {
  variant_ref: string;
  name: string;
  price: string;
  is_available: boolean;
  modifier_groups: SelfOrderModifierGroup[];
}

export interface SelfOrderProduct {
  product_ref: string;
  name: string;
  description: string | null;
  category: { slug: string; name: string } | null;
  image_url: string | null;
  variants: SelfOrderVariant[];
}

export interface SelfOrderCategory {
  slug: string;
  name: string;
}

export interface SelfOrderPricingConfig {
  tax_percent: string;
  service_charge_percent: string;
  tax_inclusive: boolean;
  service_charge_taxable: boolean;
}

export interface SelfOrderMenu {
  outlet: SelfOrderOutletInfo;
  table_label: string;
  is_accepting_orders: boolean;
  unavailable_reason: string | null;
  categories: SelfOrderCategory[];
  products: SelfOrderProduct[];
  pricing: SelfOrderPricingConfig;
}

export interface SelfOrderPricing {
  subtotal: string;
  service_charge_amount: string;
  tax_amount: string;
  estimated_total: string;
}

export interface SelfOrderItemPayload {
  product_ref: string;
  variant_ref: string;
  qty: number;
  modifiers: string[];
  item_note: string | null;
}

export interface SelfOrderQuotePayload {
  guest_name: string | null;
  order_note: string | null;
  items: SelfOrderItemPayload[];
}

export interface SelfOrderSubmitPayload extends SelfOrderQuotePayload {
  expected_total: string;
}

export interface SelfOrderQuoteResponse {
  pricing: SelfOrderPricing;
  items: Array<Record<string, unknown>>;
}

export interface SelfOrderRequestModifier {
  modifier_ref: string | null;
  name: string;
  price_delta: string;
}

export interface SelfOrderRequestItem {
  name: string;
  variant_name: string | null;
  qty: number;
  unit_price: string;
  modifiers: SelfOrderRequestModifier[];
  modifiers_total: string;
  line_total: string;
  item_note: string | null;
}

export interface SelfOrderRequest {
  request_code: string;
  status: SelfOrderRequestStatus;
  table_label: string | null;
  guest_name: string | null;
  order_note: string | null;
  subtotal: string;
  service_charge_amount: string;
  tax_amount: string;
  estimated_total: string;
  expires_at: string | null;
  open_bill_round_no: number | null;
  reject_reason: string | null;
  items: SelfOrderRequestItem[];
}

export interface SelfOrderSubmitData {
  request: SelfOrderRequest;
  tracking_token: string | null;
  replayed: boolean;
}

export interface PosSelfOrderQueueItem {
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
  created_at: string | null;
  items: Array<{
    name: string;
    variant_name: string | null;
    qty: number;
    unit_price: string;
    modifiers: string[];
    modifiers_total: string;
    line_total: string;
    item_note: string | null;
  }>;
}

export interface PosSelfOrderQueueResponse {
  enabled: boolean;
  data: PosSelfOrderQueueItem[];
  pending_count: number;
}

export interface SelfOrderCartModifier {
  modifier_ref: string;
  name: string;
  price_delta: string;
}

export interface SelfOrderCartLine {
  key: string;
  product_ref: string;
  variant_ref: string;
  name: string;
  variant_name: string;
  unit_price: string;
  modifiers: SelfOrderCartModifier[];
  modifiers_total: string;
  qty: number;
  item_note: string | null;
  line_total: string;
}
