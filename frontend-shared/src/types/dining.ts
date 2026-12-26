/**
 * Open Bill / dining contracts shared by POS and Back Office.
 * Money is always a 2-decimal bcmath string.
 */

export type DiningTableStatus = 'available' | 'occupied' | 'bill_printed';

export type OpenBillStatus = 'open' | 'settled' | 'cancelled' | 'merged' | 'split';

export type OpenBillItemStatus = 'draft' | 'fired' | 'voided' | 'split';

export interface DiningTableActiveBill {
  id: number;
  bill_number: string;
  status: OpenBillStatus;
  bill_printed_at: string | null;
  running_subtotal: string;
  equal_split_index?: number | null;
  equal_split_count?: number | null;
  is_equal_split_share?: boolean;
}

export interface DiningTableSummary {
  id: number;
  code: string;
  name: string;
  capacity: number;
  status: DiningTableStatus;
  active_bill_id: number | null;
  guest_label: string | null;
  running_subtotal: string;
  opened_at: string | null;
  active_bills_count: number;
  has_split_bills: boolean;
  active_bills: DiningTableActiveBill[];
}

export interface DiningAreaWithTables {
  id: number;
  name: string;
  tables: DiningTableSummary[];
}

export interface OpenBillModifierLine {
  modifier_group_id?: number;
  modifier_option_id?: number;
  group_name: string;
  option_name: string;
  price_delta: string;
}

export interface OpenBillItemLine {
  id: number;
  origin_bill_id: number;
  split_from_item_id?: number | null;
  origin_bill_number: string | null;
  product_name: string;
  variant_name: string;
  sku: string;
  quantity: number;
  unit_price: string;
  modifiers_unit_total: string;
  line_subtotal: string;
  notes: string | null;
  status: OpenBillItemStatus;
  round_no: number | null;
  fired_at: string | null;
  voided_at: string | null;
  void_reason: string | null;
  modifiers: OpenBillModifierLine[];
}

export interface OpenBillSiblingLine {
  id: number;
  bill_number: string;
  status: OpenBillStatus;
  bill_printed_at: string | null;
  running_subtotal: string;
  equal_split_index?: number | null;
  equal_split_count?: number | null;
  is_equal_split_share?: boolean;
}

export interface OpenBillEventLine {
  id: number;
  event_type: string;
  actor: string | null;
  approved_by: string | null;
  reason: string | null;
  metadata: Record<string, unknown> | null;
  occurred_at: string;
}

import type { OpenBillPaymentIntentContext } from './payment';

export interface OpenBill {
  id: number;
  bill_number: string;
  status: OpenBillStatus;
  version: number;
  current_round_no: number;
  guest_label: string | null;
  split_group_id: number;
  split_group_version?: number;
  is_split_group: boolean;
  active_siblings_count: number;
  sibling_bills: OpenBillSiblingLine[];
  equal_split_parent_bill_id?: number | null;
  equal_split_index?: number | null;
  equal_split_count?: number | null;
  equal_split_allocated_subtotal?: string | null;
  equal_split_allocated_service_charge?: string | null;
  equal_split_allocated_item_tax?: string | null;
  equal_split_allocated_service_charge_tax?: string | null;
  equal_split_allocated_tax?: string | null;
  equal_split_allocated_rounding?: string | null;
  equal_split_allocated_grand_total?: string | null;
  is_equal_split_share?: boolean;
  is_equal_split_parent?: boolean;
  payment_intent?: OpenBillPaymentIntentContext | null;
  dining_table: { id: number; code: string; name: string } | null;
  channel: { id: number; code: string; name: string; type: string };
  channel_rates: {
    tax_percent: string;
    service_charge_percent: string;
    commission_percent: string;
    tax_inclusive: boolean;
    service_charge_taxable: boolean;
  };
  running_subtotal: string;
  pricing?: {
    subtotal_amount: string;
    service_charge_amount: string;
    item_tax_amount: string;
    service_charge_tax_amount: string;
    tax_amount: string;
    rounding_amount: string;
    grand_total: string;
  };
  proforma: { printed_at: string | null; print_count: number; needs_reprint: boolean };
  items: OpenBillItemLine[];
  events: OpenBillEventLine[];
  opened_at: string;
  settled_at: string | null;
  cancelled_at: string | null;
}

export interface OpenBillSplitResult {
  source_bill: OpenBill;
  child_bill: OpenBill;
}

export interface OpenBillEqualSplitResult {
  source_bill: OpenBill;
  parent_bill: OpenBill;
  share_bills: OpenBill[];
}

export interface OpenBillQuote {
  bill_id: number;
  bill_number: string;
  bill_version?: number;
  subtotal_amount: string;
  service_charge_amount: string;
  item_tax_amount: string;
  service_charge_tax_amount: string;
  tax_amount: string;
  rounding_amount: string;
  grand_total: string;
  payment_policy: {
    cash_rounding_mode: string;
    enabled_payment_methods: string[];
    require_reference_for_edc: boolean;
    require_reference_for_transfer: boolean;
    max_split_payments: number;
    qris_mode?: 'manual_static' | 'dynamic_gateway' | 'both';
    gateway_enabled?: boolean;
    gateway_provider?: string | null;
  };
  items: Array<{
    item_id: number;
    product_name: string;
    variant_name: string;
    quantity: number;
    unit_price: string;
    line_subtotal: string;
    modifiers: Array<{ option_name: string; price_delta: string }>;
  }>;
}

export interface OpenBillKotTicket {
  bill_number: string;
  round_no: number;
  table_label: string | null;
  channel_name: string;
  cashier_username: string;
  items: Array<{
    item_id: number;
    product_name: string;
    variant_name: string;
    quantity: number;
    modifiers: string[];
    notes: string | null;
  }>;
}
