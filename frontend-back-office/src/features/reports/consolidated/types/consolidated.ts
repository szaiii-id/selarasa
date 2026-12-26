import type { ReportPreset } from '@shared/types/report';

export type ConsolidatedTzMode = 'outlet_local' | 'reference_tz';

export interface ConsolidatedReportFilters {
  preset?: ReportPreset;
  date_from?: string;
  date_to?: string;
  outlet_ids?: number[];
  include_inactive?: boolean;
  tz_mode?: ConsolidatedTzMode;
  reference_timezone?: string;
}

export interface ConsolidatedPeriod {
  preset: ReportPreset;
  tz_mode: ConsolidatedTzMode;
  reference_timezone: string | null;
  date_from: string;
  date_to: string;
  granularity: 'hour' | 'day';
  days: number;
}

export interface ConsolidatedOutletMeta {
  id: number;
  code: string;
  name: string;
  timezone: string;
  is_active: boolean;
  date_from: string;
  date_to: string;
  window_start_utc: string;
  window_end_utc: string;
}

export interface ConsolidatedMeta {
  outlets: ConsolidatedOutletMeta[];
  total_outlets: number;
  include_inactive: boolean;
  tz_mode: ConsolidatedTzMode;
  reference_timezone: string | null;
}

export interface ConsolidatedSalesSummary {
  completed_order_count: number;
  subtotal_amount: string;
  service_charge_amount: string;
  item_tax_amount: string;
  service_charge_tax_amount: string;
  tax_amount: string;
  rounding_amount: string;
  grand_total: string;
  commission_amount: string;
  net_proceeds: string;
  merchant_payout_estimate: string;
  aov_total: string | null;
  costed_order_count: number;
  uncosted_order_count: number;
  unvalued_order_count: number;
  not_applicable_order_count: number;
  hpp_coverage_percent: string | null;
  costed_net_proceeds: string;
  costed_total_hpp: string;
  gross_margin_amount: string;
  gross_margin_pct: string | null;
  food_cost_pct: string | null;
}

export interface ConsolidatedSalesOutletRow extends ConsolidatedSalesSummary {
  outlet_id: number;
  outlet_code: string;
  outlet_name: string;
  timezone: string;
  is_active: boolean;
  date_from: string;
  date_to: string;
  window_start_utc: string;
  window_end_utc: string;
}

export interface ConsolidatedSalesTrendPoint {
  date: string;
  completed_order_count: number;
  grand_total: string;
  net_proceeds: string;
}

export interface ConsolidatedSalesResponse {
  period: ConsolidatedPeriod;
  meta: ConsolidatedMeta;
  data: {
    summary: ConsolidatedSalesSummary;
    by_outlet: ConsolidatedSalesOutletRow[];
    trend: ConsolidatedSalesTrendPoint[];
  };
}

export interface ConsolidatedInventorySummary {
  outlet_count: number;
  inventory_qty: string;
  movement_count: string;
  net_qty_change: string;
  inbound_qty: string;
  outbound_qty: string;
  transfer_in_qty: string;
  transfer_out_qty: string;
  transfer_return_qty: string;
  active_transfer_count: number;
  active_transfer_item_count: number;
  active_in_transit_qty: string;
  outlet_inventory_value?: string | null;
  net_value_change?: string | null;
  unvalued_movements_count?: string;
  in_transit_value?: string | null;
  in_transit_valued_item_count?: number;
  in_transit_unvalued_item_count?: number;
  has_unvalued_in_transit?: boolean;
  total_company_inventory_value?: string | null;
}

export interface ConsolidatedInventoryOutletRow {
  outlet_id: number;
  outlet_code: string;
  outlet_name: string;
  timezone: string;
  is_active: boolean;
  date_from: string;
  date_to: string;
  window_start_utc: string;
  window_end_utc: string;
  material_count: number;
  inventory_qty: string;
  movement_count: number;
  net_qty_change: string;
  inbound_qty: string;
  outbound_qty: string;
  transfer_in_qty: string;
  transfer_out_qty: string;
  transfer_return_qty: string;
  in_transit_out_count: number;
  in_transit_in_count: number;
  in_transit_out_qty: string;
  in_transit_in_qty: string;
  outlet_inventory_value?: string | null;
  net_value_change?: string | null;
  unvalued_movements_count?: number;
  in_transit_out_value?: string | null;
  in_transit_in_value?: string | null;
  in_transit_out_unvalued_item_count?: number;
  in_transit_in_unvalued_item_count?: number;
}

export interface ConsolidatedActiveTransfer {
  id: number;
  transfer_number: string;
  status: string;
  source_outlet_id: number;
  source_outlet_code: string;
  source_outlet_name: string;
  destination_outlet_id: number;
  destination_outlet_code: string;
  destination_outlet_name: string;
  dispatched_at: string | null;
  in_transit_age_hours: number | null;
  is_overdue_24h: boolean;
  is_critical_48h: boolean;
  item_count: number;
  total_qty: string;
  value?: string | null;
  valued_item_count?: number;
  unvalued_item_count?: number;
}

export interface ConsolidatedInventoryResponse {
  period: ConsolidatedPeriod;
  meta: ConsolidatedMeta;
  data: {
    summary: ConsolidatedInventorySummary;
    by_outlet: ConsolidatedInventoryOutletRow[];
    active_transfers: ConsolidatedActiveTransfer[];
  };
}
