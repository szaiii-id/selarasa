/**
 * Order Engine contracts shared by the POS app and its tests.
 * Mirrors the cashier-safe payloads of /api/v1/pos/orders*.
 */

export type OrderStatus = 'completed' | 'voided' | 'partially_paid' | 'cancelled';

export type OrderPaymentMethod =
  | 'cash'
  | 'qris'
  | 'edc_debit'
  | 'edc_credit'
  | 'bank_transfer'
  | 'external_aggregator';

export type OrderChannelType = 'direct' | 'aggregator';

export interface OrderChannelRef {
  id: number;
  code: string;
  name: string;
  type: OrderChannelType;
}

// ==========================================
// QUOTE
// ==========================================

export interface OrderQuoteModifier {
  modifier_option_id: number;
  group_name: string;
  option_name: string;
  price_delta: string;
}

export interface OrderQuoteItem {
  variant_id: number;
  product_name: string;
  variant_name: string;
  quantity: number;
  unit_base_price: string;
  unit_modifiers_total: string;
  unit_price: string;
  line_subtotal: string;
  modifiers: OrderQuoteModifier[];
}

export interface OrderQuote {
  channel: OrderChannelRef;
  channel_config_hash: string;
  tax_inclusive: boolean;
  subtotal_amount: string;
  service_charge_amount: string;
  item_tax_amount: string;
  service_charge_tax_amount: string;
  tax_amount: string;
  rounding_amount: string;
  grand_total: string;
  items: OrderQuoteItem[];
  /** True when the bill was computed locally from the offline bootstrap snapshot. */
  offline?: boolean;
  payment_policy?: {
    cash_rounding_mode: string;
    enabled_payment_methods: string[];
    require_reference_for_edc: boolean;
    require_reference_for_transfer: boolean;
    max_split_payments: number;
    qris_mode?: 'manual_static' | 'dynamic_gateway' | 'both';
    gateway_enabled?: boolean;
    gateway_provider?: string | null;
  };
  full_cash_rounding_preview?: {
    rounding_amount: string;
    cash_payable: string;
  };
}

export interface OrderQuoteRequestItem {
  variant_id: number;
  quantity: number;
  selected_option_ids?: number[];
  notes?: string | null;
}

export interface OrderQuoteRequest {
  channel_id: number;
  items: OrderQuoteRequestItem[];
}

// ==========================================
// CHECKOUT
// ==========================================

export interface OrderCheckoutItem {
  variant_id: number;
  quantity: number;
  selected_option_ids: number[];
  expected_unit_price?: string | null;
  expected_modifier_price_deltas?: Record<number, string> | null;
  notes?: string | null;
}

export type PaymentMethod =
  | 'cash'
  | 'qris'
  | 'edc_debit'
  | 'edc_credit'
  | 'bank_transfer'
  | 'external_aggregator';

export interface CheckoutPaymentLine {
  payment_method: PaymentMethod;
  amount: string;
  cash_received?: string | null;
  external_reference?: string | null;
  reference_number?: string | null;
  issuer_label?: string | null;
  card_last4?: string | null;
}

export type MixedPaymentMethod =
  | 'cash'
  | 'edc_debit'
  | 'edc_credit'
  | 'bank_transfer'
  | 'qris_dynamic';

export interface OrderPaymentLegPayload {
  payment_method: MixedPaymentMethod;
  amount?: string;
  requested_amount?: string;
  applied_amount?: string;
  tendered_amount?: string;
  cash_received?: string;
  reference_number?: string;
  reference_code?: string;
  issuer_label?: string;
  card_last4?: string;
}

export interface CancelPaymentSessionPayload {
  reason: string;
  void_reference?: string;
  edc_void_confirmed?: boolean;
}

export interface OrderCheckoutRequest {
  channel_id: number;
  expected_channel_config_hash: string;
  expected_grand_total: string;
  customer_note?: string | null;
  items: OrderCheckoutItem[];
  payments: CheckoutPaymentLine[];
  expected_rounding_mode?: string | null;
}

// ==========================================
// PERSISTED ORDER
// ==========================================

export interface OrderPaymentSnapshot {
  id: number;
  payment_method: OrderPaymentMethod;
  provider: string;
  payment_status: string;
  status?: 'posted' | 'voided';
  amount: string;
  applied_amount?: string;
  tendered_amount?: string | null;
  cash_received: string | null;
  change_amount: string;
  external_reference: string | null;
  reference_number: string | null;
  external_payment_id?: string | null;
  issuer_label: string | null;
  card_last4: string | null;
  payment_intent_id?: number | null;
  voided_at?: string | null;
  void_reason?: string | null;
  void_reference?: string | null;
}

export interface OrderItemModifierSnapshot {
  group_name: string;
  option_name: string;
  price_delta: string;
}

export interface OrderItemSnapshot {
  id: number;
  product_name: string;
  variant_name: string;
  sku: string;
  quantity: number;
  unit_price: string;
  line_subtotal: string;
  notes: string | null;
  modifiers: OrderItemModifierSnapshot[];
  allow_restock_on_refund?: boolean;
}

export interface PosOrder {
  id: number;
  order_number: string;
  status: OrderStatus;
  version: number;
  channel: OrderChannelRef;
  subtotal_amount: string;
  service_charge_amount: string;
  item_tax_amount: string;
  service_charge_tax_amount: string;
  tax_amount: string;
  tax_inclusive: boolean;
  rounding_amount: string;
  grand_total: string;
  paid_amount?: string;
  remaining_amount?: string;
  open_bill_id?: number | null;
  inventory_deduction_status?: 'posted' | 'deferred' | 'not_required';
  total_paid: string;
  payments: OrderPaymentSnapshot[];
  items: OrderItemSnapshot[];
  customer_note: string | null;
  completed_at: string;
  active_payment_intent?: import('./payment').PaymentIntent | null;
}

export interface PosOrderSummary {
  id: number;
  order_number: string;
  status: OrderStatus;
  version: number;
  channel: OrderChannelRef;
  item_count: number;
  payment_method: OrderPaymentMethod | null;
  grand_total: string;
  completed_at: string;
}

export interface OrderHistoryFilters {
  search?: string;
  channel_id?: number;
  status?: OrderStatus;
  per_page?: number;
  page?: number;
}

// ==========================================
// ERRORS
// ==========================================

export interface OrderCatalogChange {
  variant_id?: number;
  modifier_option_id?: number;
  type: string;
  reason?: string;
  expected_unit_price?: string;
  current_unit_price?: string;
  expected_price_delta?: string | null;
  current_price_delta?: string | null;
  expected_grand_total?: string;
  current_grand_total?: string;
  expected_channel_config_hash?: string;
  current_channel_config_hash?: string;
}

export interface OrderStockShortage {
  raw_material_name: string;
  sku: string;
}

export type OrderErrorCode =
  | 'no_open_shift'
  | 'shift_not_open'
  | 'grace_period_exhausted'
  | 'catalog_changed'
  | 'insufficient_stock'
  | 'insufficient_payment'
  | 'idempotency_conflict'
  | 'already_voided'
  | 'version_conflict'
  | 'open_bill_not_open'
  | 'table_occupied'
  | 'has_draft_items'
  | 'empty_bill'
  | 'item_not_fired'
  | 'split_leaves_no_fired_item'
  | 'cannot_move_split_bill'
  | 'cannot_modify_equal_split_share'
  | 'equal_split_partially_settled'
  | 'supervisor_approval_required'
  | 'invalid_supervisor_credentials'
  | 'insufficient_available_stock'
  | 'shift_overtime_locked'
  | 'channel_mismatch'
  | 'item_already_fired'
  | 'payment_intent_pending'
  | 'payment_unsettled_exists'
  | 'pending_payment_intents'
  | 'gateway_refund_required'
  | 'invalid_intent_state'
  | 'gateway_disabled'
  | 'sandbox_forbidden_in_production'
  | 'refund_exceeds_amount'
  | 'refund_item_exceeds_quantity'
  | 'invalid_refund_state'
  | 'partial_refund_requires_order'
  | 'unsettled_refund_must_be_full'
  | 'mdr_rate_overlap'
  | 'shift_has_partially_paid_orders'
  | 'active_qris_intent_exists'
  | 'order_partially_paid'
  | 'payment_exceeds_remaining'
  | 'edc_void_reference_required'
  | 'product_not_restockable'
  | 'restock_blocked_offline_deferred'
  | 'restock_missing_sale_out_snapshot'
  | 'restock_exceeds_refunded'
  | 'invalid_refund_restock_state'
  | 'inventory_target_needs_cost_baseline'
  | 'inventory_unvalued_into_valued_stock'
  | 'validation'
  | 'unknown';

export interface OrderError {
  code: OrderErrorCode;
  message: string;
  status: number | null;
  changes?: OrderCatalogChange[];
  stockShortages?: OrderStockShortage[];
  validationErrors?: Record<string, string[]>;
}

// ==========================================
// BACK OFFICE MONITORING & VOID
// ==========================================

export interface BackOfficeOrderFilters {
  search?: string;
  channel_id?: number;
  status?: OrderStatus;
  cashier_user_id?: string;
  date_from?: string;
  date_to?: string;
  per_page?: number;
  page?: number;
}

export interface OrderFinancials {
  commission_amount: string;
  net_proceeds: string;
  merchant_payout_estimate: string;
  total_hpp: string | null;
  gross_margin: string | null;
}

export interface OrderOutletRef {
  id: number;
  code?: string | null;
  name?: string | null;
  timezone?: string;
}

export interface BackOfficeOrderSummary {
  id: number;
  order_number: string;
  status: OrderStatus;
  version: number;
  outlet: OrderOutletRef;
  cashier: { id: string; name: string } | null;
  shift: { id: number; name: string | null; started_at?: string | null } | null;
  channel: OrderChannelRef;
  item_count: number;
  payment_method: OrderPaymentMethod | null;
  grand_total: string;
  commission_amount: string;
  net_proceeds: string;
  merchant_payout_estimate: string;
  total_hpp: string | null;
  hpp_status: string;
  is_grace_period_order: boolean;
  has_stock_warning: boolean;
  completed_at: string;
  voided_at: string | null;
}

export interface BackOfficeOrderModifier {
  modifier_group_id: number;
  modifier_option_id: number;
  group_name: string;
  option_name: string;
  price_delta: string;
}

export interface BackOfficeOrderItem {
  id: number;
  product_id: number;
  product_variant_id: number;
  product_name: string;
  variant_name: string;
  sku: string;
  is_taxable: boolean;
  is_service_chargeable: boolean;
  unit_base_price: string;
  unit_modifiers_total: string;
  unit_price: string;
  quantity: number;
  line_subtotal: string;
  unit_hpp: string | null;
  line_hpp: string | null;
  hpp_status: string;
  notes: string | null;
  modifiers: BackOfficeOrderModifier[];
}

export interface BackOfficeOrderPayment {
  id: number;
  payment_method: OrderPaymentMethod;
  amount: string;
  cash_received: string | null;
  change_amount: string;
  external_reference: string | null;
  paid_at: string | null;
}

export interface OrderStockMovement {
  id: number;
  movement_type: string;
  raw_material: { id: number; name: string | null; sku: string | null };
  qty_delta: string;
  unit_cost: string | null;
  reference_movement_id: number | null;
  created_at: string;
}

export interface BackOfficeOrderDetail {
  id: number;
  order_number: string;
  status: OrderStatus;
  version: number;
  is_grace_period_order: boolean;
  has_stock_warning: boolean;
  outlet: OrderOutletRef | null;
  cashier: { id: string; name: string; username: string } | null;
  cashier_shift_id: number;
  shift_is_open: boolean;
  payment_method: OrderPaymentMethod | 'split' | null;
  channel: OrderChannelRef;
  channel_config_snapshot: {
    commission_percent: string;
    tax_rate_percent: string;
    service_charge_rate_percent: string;
    tax_inclusive: boolean;
    service_charge_taxable: boolean;
  };
  amounts: {
    subtotal_amount: string;
    service_charge_amount: string;
    item_tax_amount: string;
    service_charge_tax_amount: string;
    tax_amount: string;
    rounding_amount: string;
    grand_total: string;
  };
  financials: OrderFinancials;
  hpp_status: string;
  total_paid: string;
  cash_paid_total: string;
  non_cash_direct_paid_total: string;
  aggregator_paid_total: string;
  items: BackOfficeOrderItem[];
  payments: BackOfficeOrderPayment[];
  stock_movements: OrderStockMovement[];
  customer_note: string | null;
  void: {
    voided_at: string | null;
    voided_by: string | null;
    void_reason: string | null;
  };
  completed_at: string;
  created_at: string;
  updated_at: string;
}

export interface OrderVoidRequest {
  expected_version: number;
  reason: string;
}
