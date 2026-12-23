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
  tender_count: number;
  amount_total: string;
  voided_tender_count: number;
  cash_received: string;
  change_amount: string;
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
