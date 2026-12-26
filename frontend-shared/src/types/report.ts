import type { UserRole } from './auth';

/**
 * Back Office report contracts shared with the BO app and its tests.
 * Mirrors PRD-SR-REP-001; money is always a 2-decimal bcmath string.
 */

export type ReportPreset = 'today' | '7d' | '30d' | 'this_month' | 'custom';

export interface ReportPeriod {
  preset: ReportPreset;
  timezone: string;
  date_from: string;
  date_to: string;
  previous_date_from: string;
  previous_date_to: string;
  granularity: 'hour' | 'day';
}

export interface ReportFilters {
  preset?: ReportPreset;
  date_from?: string;
  date_to?: string;
  channel_id?: number;
  payment_method?: 'cash' | 'external_aggregator';
  category_id?: number;
  group_by?: 'variant' | 'product';
  sort_by?: 'quantity' | 'subtotal' | 'gross_margin';
  search?: string;
  per_page?: number;
  page?: number;
}

export interface ReportKpi {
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
  aov: string | null;
  costed_order_count: number;
  uncosted_order_count: number;
  not_applicable_order_count: number;
  hpp_coverage_percent: string | null;
  costed_net_proceeds: string;
  costed_total_hpp: string;
  gross_margin_amount: string;
  food_cost_percent: string | null;
  gross_margin_percent: string | null;
  rounding_total?: string;
  target_food_cost_percent?: string | null;
  voided_cohort_count?: number;
  voided_cohort_total?: string;
  void_rate_percent?: string | null;
}

export interface ReportTrendPoint {
  bucket: string;
  label: string;
  order_count: number;
  grand_total: string;
  net_proceeds: string;
}

export interface ReportChannelRow {
  channel_code: string;
  channel_name: string;
  channel_type: string;
  order_count: number;
  grand_total: string;
  commission_amount: string;
  net_proceeds: string;
  costed_order_count: number;
  hpp_coverage_percent: string | null;
  food_cost_percent: string | null;
}

export interface ReportPaymentRow {
  payment_method: string;
  source_payment_method?: string;
  provider_group?: 'manual' | 'gateway';
  tender_count: number;
  amount_total: string;
  voided_tender_count: number;
  cash_received: string;
  change_amount: string;
}

export interface ReportOrderRevenueView {
  order_gross_captured: string;
  order_refund_succeeded_total: string;
  order_refund_outstanding_total: string;
  order_net_collected: string;
  mdr_estimated_total: string;
  net_after_estimated_mdr: string;
  reconciled_actual_mdr_total: string | null;
}

export interface ReportGatewayCashflowView {
  intent_gross_captured: string;
  captured_in_flight_total: string;
  unsettled_captured_total: string;
  intent_refund_succeeded_total: string;
  intent_refund_outstanding_total: string;
  intent_net_collected: string;
  unsettled_net_holding_total: string;
}

export interface ReportPaymentViews {
  order_revenue: ReportOrderRevenueView;
  gateway_cashflow: ReportGatewayCashflowView;
  period_refund_succeeded_total: string;
}

export interface ReportTopVariant {
  product_variant_id: number;
  product_name: string;
  variant_name: string;
  quantity: number;
  subtotal: string;
}

export interface ReportCashSummary {
  reconciled_shift_count: number;
  balanced_count: number;
  short_count: number;
  over_count: number;
  total_variance: string;
  excluded_shift_counts: {
    open: number;
    pending_count: number;
    legacy_unreconciled: number;
  };
}

export interface ReportAlerts {
  uncosted_orders_count: number;
  post_close_voids_today_count: number;
  post_close_voids_today_total: string;
  pending_count_shifts: number;
  unnoted_variance_shifts: number;
  low_stock_materials_count: number;
}

export interface DashboardReport {
  period: ReportPeriod;
  kpi: ReportKpi;
  previous_kpi: ReportKpi;
  delta_percent: Record<string, string | null>;
  trend: ReportTrendPoint[];
  by_channel: ReportChannelRow[];
  top_variants: ReportTopVariant[];
  cash_summary: ReportCashSummary;
  alerts: ReportAlerts;
}

export interface PostCloseVoidActivity {
  void_count: number;
  cash_total: string;
  aggregator_total: string;
}

export interface SalesReport {
  period: ReportPeriod;
  summary: ReportKpi;
  previous_summary: ReportKpi;
  delta_percent: Record<string, string | null>;
  trend: ReportTrendPoint[];
  by_channel: ReportChannelRow[];
  by_payment_method: ReportPaymentRow[];
  payment_views?: ReportPaymentViews;
  void_cohort: { voided_cohort_count: number; voided_cohort_total: string };
  post_close_void_activity: PostCloseVoidActivity;
}

export interface ProductReportRow {
  group_id: number;
  group_by: 'product' | 'variant';
  product_name: string;
  variant_name: string | null;
  sku: string | null;
  quantity: number;
  subtotal: string;
  line_count: number;
  costed_line_count: number;
  uncosted_line_count: number;
  hpp_coverage_percent: string | null;
  costed_net_proceeds: string;
  costed_total_hpp: string;
  gross_margin_amount: string;
  food_cost_percent: string | null;
  gross_margin_percent: string | null;
}

export interface ReportMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface ProductReportResponse {
  data: ProductReportRow[];
  meta: ReportMeta;
  period: ReportPeriod;
}

export interface ShiftReportRow {
  reconciliation_id: number;
  shift_id: number;
  cashier_name: string;
  reconciliation_type: string;
  reconciliation_status: string;
  opening_balance: string;
  cash_sales_gross: string;
  aggregator_sales_total: string;
  cash_in_total: string;
  cash_out_total: string;
  expected_balance: string;
  closing_balance: string;
  variance: string;
  variance_status: 'short' | 'over' | 'balanced';
  requires_variance_note: boolean;
  post_close_void_count: number;
  post_close_void_total: string;
  shift_ended_at: string;
  reconciled_at: string;
}

export interface ShiftReportSummary {
  reconciled_count: number;
  balanced_count: number;
  short_count: number;
  over_count: number;
  cash_sales_gross: string;
  aggregator_sales_total: string;
  cash_in_total: string;
  cash_out_total: string;
  expected_balance: string;
  closing_balance: string;
  total_variance: string;
  post_close_void_total: string;
  excluded_shift_counts: {
    open: number;
    pending_count: number;
    legacy_unreconciled: number;
  };
}

export interface ShiftReportResponse {
  period: ReportPeriod;
  summary: ShiftReportSummary;
  data: ShiftReportRow[];
  meta: ReportMeta;
}

export interface InventoryOverview {
  date: string;
  timezone: string;
  active_raw_materials_count: number;
  low_stock_count: number;
  low_stock_materials: Array<{
    raw_material_id: number;
    name: string;
    stock_qty: string;
    minimum_stock: string;
    unit_code: string | null;
  }>;
  movements_today_counts: Record<string, number>;
  active_products_count: number;
  active_variants_count: number;
}

// ==========================================
// INVENTORY OPERATIONAL REPORTS (PRD-SR-REP-002)
// ==========================================

export type InventoryReportTab = 'ringkasan' | 'opname' | 'variance' | 'waste' | 'kartu-stok';

export type InventoryReportExportType = 'summary' | 'adjustments' | 'variance' | 'waste' | 'stock-card';

export type InventoryAdjustmentDirection = 'all' | 'surplus' | 'deficit';

export type InventoryVarianceSort =
  | 'name_asc'
  | 'name_desc'
  | 'variance_desc'
  | 'variance_asc'
  | 'variance_qty_desc'
  | 'variance_qty_asc'
  | 'actual_desc'
  | 'actual_asc';

export interface InventoryReportFilters {
  preset?: ReportPreset;
  date_from?: string;
  date_to?: string;
  category_id?: number;
  search?: string;
  only_with_movements?: boolean;
  raw_material_id?: number;
  direction?: InventoryAdjustmentDirection;
  include_reversed?: boolean;
  anchor_only?: boolean;
  sort?: InventoryVarianceSort;
  movement_type?: string;
  page?: number;
  per_page?: number;
}

export interface InventoryVarianceRow {
  raw_material_id: number;
  sku: string;
  name: string;
  category_id: number | null;
  category_name: string | null;
  base_unit_code: string | null;
  opening_qty: string;
  inbound_qty: string;
  closing_qty: string;
  sale_usage_qty: string;
  waste_usage_qty: string;
  other_usage_qty: string;
  actual_usage_qty: string;
  theoretical_qty: string;
  variance_qty: string;
  variance_percent: string | null;
  unexplained_variance_qty: string;
  is_anchored: boolean;
  wac_unit_cost?: string | null;
  theoretical_value?: string | null;
  actual_usage_value?: string | null;
  variance_value?: string | null;
  unexplained_variance_value?: string | null;
  unvalued_movements_count?: number;
  has_legacy_unvalued?: boolean;
}

export interface InventoryVarianceResponse {
  period: ReportPeriod;
  bom_source: 'current_recipe';
  anchor_status: 'anchored' | 'book_only';
  anchor: { posted_opname_count: number };
  data: InventoryVarianceRow[];
  totals: Record<string, unknown>;
  meta: ReportMeta;
}

export interface InventoryUnvaluedFields {
  unvalued_movements_count?: number;
  has_legacy_unvalued?: boolean;
}

export interface InventoryMovementUser {
  id: string;
  name: string;
  role: UserRole;
}

export interface InventorySummaryRow extends InventoryUnvaluedFields {
  raw_material_id: number;
  sku: string;
  name: string;
  category_id: number | null;
  category_name: string | null;
  base_unit_code: string | null;
  opening_qty: string;
  inbound_qty: string;
  sale_out_qty: string;
  waste_out_qty: string;
  manual_out_qty: string;
  adjustment_qty: string;
  reversal_qty: string;
  net_change_qty: string;
  closing_qty: string;
  movement_count: number;
  opening_value?: string | null;
  value_delta?: string | null;
  closing_value?: string | null;
}

export interface InventorySummaryTotals extends InventoryUnvaluedFields {
  material_count: number;
  movement_count: number;
  opening_qty: string;
  inbound_qty: string;
  sale_out_qty: string;
  waste_out_qty: string;
  manual_out_qty: string;
  adjustment_qty: string;
  reversal_qty: string;
  net_change_qty: string;
  closing_qty: string;
  opening_value?: string | null;
  value_delta?: string | null;
  closing_value?: string | null;
}

export interface InventorySummaryResponse {
  period: ReportPeriod;
  totals: InventorySummaryTotals;
  summary?: InventorySummaryTotals;
  data: InventorySummaryRow[];
  meta: ReportMeta;
}

export interface InventoryCostSnapshotFields {
  unit_cost_snapshot?: string | null;
  value_before?: string | null;
  value_delta?: string | null;
  value_after?: string | null;
  gross_total_cost?: string | null;
  discount_amount?: string | null;
  allocated_extra_cost?: string | null;
  net_total_cost?: string | null;
  wac_before?: string | null;
  wac_after?: string | null;
  cost_source?: string | null;
  cost_input_mode?: string | null;
  is_unvalued?: boolean;
}

export interface InventoryAdjustmentRow extends InventoryCostSnapshotFields {
  id: number;
  raw_material_id: number;
  sku: string;
  material_name: string;
  category_id: number | null;
  category_name: string | null;
  movement_type: string;
  qty_system: string;
  qty_actual: string;
  variance_qty: string;
  direction: 'surplus' | 'deficit' | 'neutral';
  reason: string;
  reference_id: string | null;
  is_reversed: boolean;
  reversed_by_movement_id: number | null;
  user_id: string | null;
  user_name: string | null;
  approved_by: string | null;
  approver_name: string | null;
  user: InventoryMovementUser | null;
  approver: { id: string; name: string } | null;
  created_at: string | null;
  created_at_local: string | null;
}

export interface InventoryAdjustmentTotals extends InventoryUnvaluedFields {
  adjustment_count: number;
  surplus_count: number;
  deficit_count: number;
  total_surplus_qty: string;
  total_deficit_qty: string;
  net_variance_qty: string;
  value_delta?: string | null;
}

export interface InventoryAdjustmentsResponse {
  period: ReportPeriod;
  totals: InventoryAdjustmentTotals;
  summary?: InventoryAdjustmentTotals;
  data: InventoryAdjustmentRow[];
  meta: ReportMeta;
}

export interface InventoryWasteValueFields extends InventoryUnvaluedFields {
  gross_waste_value?: string | null;
  reversed_waste_value?: string | null;
  net_waste_value?: string | null;
}

export interface InventoryWasteKpis extends InventoryWasteValueFields {
  waste_count: number;
  reversed_count: number;
  gross_waste_qty: string;
  reversed_waste_qty: string;
  net_waste_qty: string;
  net_sale_out_qty: string;
  waste_rate_percent: string | null;
}

export interface InventoryWasteRow extends InventoryCostSnapshotFields {
  id: number;
  raw_material_id: number;
  sku: string;
  material_name: string;
  category_id: number | null;
  category_name: string | null;
  movement_type: string;
  waste_qty: string;
  reversed_qty: string;
  net_waste_qty: string;
  is_reversed: boolean;
  reversed_by_movement_id: number | null;
  reason: string;
  reference_id: string | null;
  user_id: string | null;
  user_name: string | null;
  user: InventoryMovementUser | null;
  created_at: string | null;
  created_at_local: string | null;
}

export interface InventoryWasteDriverRow extends InventoryWasteValueFields {
  raw_material_id: number;
  sku: string;
  material_name: string;
  category_id: number | null;
  category_name: string | null;
  waste_count: number;
  gross_waste_qty: string;
  reversed_waste_qty: string;
  net_waste_qty: string;
}

export interface InventoryWasteReasonRow extends InventoryWasteValueFields {
  reason: string;
  waste_count: number;
  gross_waste_qty: string;
  reversed_waste_qty: string;
  net_waste_qty: string;
}

export interface InventoryWasteTrendRow extends InventoryWasteValueFields {
  date: string;
  label: string;
  gross_waste_qty: string;
  reversed_waste_qty: string;
  net_waste_qty: string;
  net_sale_out_qty: string;
  waste_rate_percent: string | null;
}

export interface InventoryWasteResponse {
  period: ReportPeriod;
  kpis: InventoryWasteKpis;
  summary?: InventoryWasteKpis;
  top_waste_drivers: InventoryWasteDriverRow[];
  top_drivers?: InventoryWasteDriverRow[];
  by_reason: InventoryWasteReasonRow[];
  reason_breakdown?: InventoryWasteReasonRow[];
  trend: InventoryWasteTrendRow[];
  data: InventoryWasteRow[];
  meta: ReportMeta;
}

export interface InventoryStockCardMaterial {
  raw_material_id: number;
  sku: string;
  name: string;
  category_id: number | null;
  category_name: string | null;
  base_unit_code: string | null;
}

export interface InventoryStockCardRow extends InventoryCostSnapshotFields {
  id: number;
  created_at: string | null;
  created_at_local: string | null;
  movement_type: string;
  raw_material_id: number;
  sku: string;
  material_name: string;
  category_id: number | null;
  category_name: string | null;
  qty_delta: string;
  balance_before: string;
  balance_after: string;
  reason: string;
  reference_id: string | null;
  reference_movement_id: number | null;
  is_reversal: boolean;
  reversed_by_movement_id: number | null;
  user_id: string | null;
  user_name: string | null;
  user: InventoryMovementUser | null;
}

export interface InventoryStockCardResponse {
  period: ReportPeriod;
  material: InventoryStockCardMaterial;
  period_opening_qty: string;
  period_closing_qty: string;
  opening_qty?: string;
  closing_qty?: string;
  period_opening_value?: string | null;
  period_closing_value?: string | null;
  opening_value?: string | null;
  closing_value?: string | null;
  value_delta?: string | null;
  unvalued_movements_count?: number;
  has_legacy_unvalued?: boolean;
  data: InventoryStockCardRow[];
  meta: ReportMeta;
}
