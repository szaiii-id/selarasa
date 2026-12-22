/**
 * ==========================================
 * SALES CHANNELS & OUTLET CONFIGURATION
 * ==========================================
 */

export type SalesChannelType = 'direct' | 'aggregator';

export interface OutletSalesChannel {
  id: number;
  outlet_id: number;
  sales_channel_id: number;
  is_active: boolean;
  commission_percent: string;
  tax_rate_percent: string;
  service_charge_rate_percent: string;
  tax_inclusive: boolean;
  service_charge_taxable: boolean;
  version: number;
  updated_by: string | null;
  updated_at: string | null;
}

export interface SalesChannel {
  id: number;
  code: string;
  name: string;
  channel_type: SalesChannelType;
  is_default: boolean;
  sort_order: number;
  is_active: boolean;
  version: number;
  /** Present on index/show, null when the outlet has no row yet. */
  outlet_setting?: OutletSalesChannel | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface SalesChannelFilters {
  search?: string;
  is_active?: 'true' | 'false';
  channel_type?: SalesChannelType;
  page?: number;
  per_page?: number;
  all?: 'true' | 'false';
}

export interface SalesChannelPayload {
  code: string;
  name: string;
  channel_type: SalesChannelType;
  sort_order?: number;
  is_active?: boolean;
}

/** `expected_version` is the optimistic lock (409 when stale). */
export interface SalesChannelUpdatePayload {
  name?: string;
  sort_order?: number;
  is_active?: boolean;
  expected_version: number;
}

export interface OutletSalesChannelPayload {
  is_active?: boolean;
  commission_percent?: string;
  tax_rate_percent?: string;
  service_charge_rate_percent?: string;
  tax_inclusive?: boolean;
  service_charge_taxable?: boolean;
  expected_version: number;
}

export interface SalesChannelPagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}
